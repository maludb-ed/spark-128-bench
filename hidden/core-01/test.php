<?php
declare(strict_types=1);
require '/hidden/checks.php';
require_once '/work/app/bootstrap.php';
require_once '/work/app/features/aiops/statements.php';

$pdo = db();
$_SESSION['member_id'] = 1; $_SESSION['member_role'] = 'organizer';
db_apply_context($pdo);

/** One ledger row; returns its id. */
function call_at(string $when, string $cost, array $o = []): int
{
    static $n = 0; $n++;
    return (int) q1("INSERT INTO prompt_ledger (occurred_at, acting_member_id, harness, provider, provider_model_id, request_id, status,
                                               input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, cost, currency, application_id)
                     VALUES (:w, 1, 'hermes', :p, 'm-1', :r, 'ok', :i, :o, :cr, :cw, :c, :cur, :app) RETURNING id",
        ['w' => $when, 'p' => $o['provider'] ?? 'deepseek', 'r' => "bench-{$n}", 'i' => $o['in'] ?? 100, 'o' => $o['out'] ?? 10,
         'cr' => $o['cr'] ?? 0, 'cw' => $o['cw'] ?? 0, 'c' => $cost, 'cur' => $o['cur'] ?? 'USD', 'app' => $o['app'] ?? null]);
}
function reset_ledger(): void
{
    su()->exec('DELETE FROM ai_usage_postings; DELETE FROM ai_periods; DELETE FROM prompt_ledger');
}
/** [calls, late_calls, amount] of a month's statement, over its non-void lines. */
function statement(string $start, ?string $provider = null): array
{
    $r = q("SELECT coalesce(sum(call_count), 0) AS c, coalesce(sum(late_calls), 0) AS l, coalesce(sum(amount), 0) AS a, coalesce(sum(input_tokens), 0) AS i
              FROM ai_usage_postings WHERE period_start = :s AND status <> 'void'" . ($provider !== null ? ' AND provider = :p' : ''),
        ['s' => $start] + ($provider !== null ? ['p' => $provider] : []))[0];
    return [(int) $r['c'], (int) $r['l'], number_format((float) $r['a'], 4, '.', ''), (int) $r['i']];
}

// ---------------------------------------------------------------- 1. an ordinary month, then its close
reset_ledger();
call_at('2025-01-01 00:00:00+00', '0.010000');
call_at('2025-01-10 09:00:00+00', '0.123456');
call_at('2025-01-31 23:30:00+00', '0.200000');
call_at('2025-02-01 00:00:00+00', '1.000000');           // February's own, not January's
attempt('rolling up an open month', function () use ($pdo) {
    $r = rollup_ai_period($pdo, '2025-01-01', '2025-01-31');
    check(($r['calls'] ?? null) === 3 && ($r['late_calls'] ?? null) === 0, 'January rolls up its own three calls, none late (got ' . json_encode($r) . ')');
    check(statement('2025-01-01') === [3, 0, '0.3335', 300], 'January statement: 3 calls, amount 0.3335 (got ' . json_encode(statement('2025-01-01')) . ')');
});
attempt('closing a month', function () use ($pdo) {
    $r = close_ai_period($pdo, '2025-01-01', '2025-01-31', 1, 'bench');
    check((int) ($r['calls'] ?? 0) === 3, 'closing January reports its three calls');
    check(q1("SELECT status FROM ai_periods WHERE period_start = '2025-01-01'") === 'closed', 'January is closed');
    $threw = false;
    try { rollup_ai_period($pdo, '2025-01-01', '2025-01-31'); } catch (RuntimeException) { $threw = true; }
    check($threw, 'a closed month refuses a roll-up');
});

// ---------------------------------------------------------------- 2. late calls for the closed month
call_at('2025-01-15 12:00:00+00', '0.500000');                       // mid-month
call_at('2025-01-31 00:00:00+00', '0.250000');                       // the first instant of the last day
call_at('2025-01-31 08:15:00+00', '0.125000', ['in' => 1000]);       // the morning of the last day
call_at('2025-01-31 23:59:59.5+00', '0.062500');                     // the last second of the last day
call_at('2025-01-31 17:00:00+00', '2.000000', ['provider' => 'openai']);   // a provider with nothing else in February
call_at('2025-02-14 10:00:00+00', '0.300000');
call_at('2025-02-28 23:59:59+00', '0.700000');
attempt('rolling up the open month after late calls', function () use ($pdo) {
    $r = rollup_ai_period($pdo, '2025-02-01', '2025-02-28');
    check(($r['calls'] ?? null) === 8, 'February counts its three calls and all five late ones: 8 (got ' . ($r['calls'] ?? 'null') . ')');
    check(($r['late_calls'] ?? null) === 5, 'five late calls are reported, the last day of January included (got ' . ($r['late_calls'] ?? 'null') . ')');
    $s = statement('2025-02-01');
    check($s[2] === '4.9375', "February's amount is 4.9375 (got {$s[2]})");
    check($s[3] === 1700, "February's input tokens include the late calls' (got {$s[3]})");
    $o = statement('2025-02-01', 'openai');
    check($o[0] === 1 && $o[1] === 1 && $o[2] === '2.0000', 'a late call on the last day from another provider gets its own line (got ' . json_encode($o) . ')');
    $note = (string) q1("SELECT note FROM ai_usage_postings WHERE period_start = '2025-02-01' AND provider = 'openai'");
    check(stripos($note, 'late') !== false, 'that line carries the late-call note');
    $d = statement('2025-02-01', 'deepseek');
    check($d[0] === 7 && $d[1] === 4, "deepseek's February line: 7 calls, 4 late (got {$d[0]}, {$d[1]})");
    check(statement('2025-01-01') === [3, 0, '0.3335', 300], 'the closed January statement did not change');
});
attempt('the roll-up is repeatable', function () use ($pdo) {
    $r = rollup_ai_period($pdo, '2025-02-01', '2025-02-28');
    check(($r['calls'] ?? null) === 8 && ($r['late_calls'] ?? null) === 5, 'rolling February up again gives the same statement');
});
attempt('the feed', function () {
    [, $tok] = fixture_application('books', 'Books');
    [$c, $j] = http('GET', '/api/v1/ledger/periods.php?period=2025-02', ['Authorization' => 'Bearer ' . $tok]);
    $t = $j['totals'][0] ?? [];
    check($c === 200 && ($j['schema'] ?? '') === 'os.ledger-period/1', "the ledger feed answers the February document ({$c})");
    check(($t['calls'] ?? null) === 8 && ($t['late_calls'] ?? null) === 5 && ($t['amount'] ?? null) === '4.9375',
        'the document totals: 8 calls, 5 late, 4.9375 (got ' . json_encode($t) . ')');
    [$c, $j] = http('GET', '/api/v1/ledger/periods.php?period=2025-01', ['Authorization' => 'Bearer ' . $tok]);
    check($c === 200 && ($j['status'] ?? '') === 'closed' && ($j['totals'][0]['calls'] ?? null) === 3, 'the closed January document still says 3 calls');
    [$c] = http('GET', '/api/v1/ledger/periods.php?period=2025-02');
    check($c === 401, 'the feed without a token is refused');
});

// ---------------------------------------------------------------- 3. a call below the high-water mark is never late
attempt('nothing counted at close is counted again', function () use ($pdo) {
    reset_ledger();
    call_at('2025-03-31 10:00:00+00', '0.400000');
    call_at('2025-03-31 23:00:00+00', '0.400000');
    close_ai_period($pdo, '2025-03-01', '2025-03-31', 1, null);
    call_at('2025-04-02 10:00:00+00', '0.100000');
    $r = rollup_ai_period($pdo, '2025-04-01', '2025-04-30');
    check(($r['calls'] ?? null) === 1 && ($r['late_calls'] ?? null) === 0, 'calls already in the closed statement are not late calls of the next month (got ' . json_encode($r) . ')');
});

// ---------------------------------------------------------------- 4. a leap February, and a 30-day month
attempt('a leap February', function () use ($pdo) {
    reset_ledger();
    call_at('2024-02-10 10:00:00+00', '0.100000');
    close_ai_period($pdo, '2024-02-01', '2024-02-29', 1, null);
    call_at('2024-02-29 13:00:00+00', '0.333300');
    call_at('2024-02-28 13:00:00+00', '0.111100');
    $r = rollup_ai_period($pdo, '2024-03-01', '2024-03-31');
    check(($r['calls'] ?? null) === 2 && ($r['late_calls'] ?? null) === 2, 'late calls of 28 and 29 February 2024 both land in March (got ' . json_encode($r) . ')');
    check(statement('2024-03-01')[2] === '0.4444', 'their amounts too');
});
attempt('a 30-day month, two currencies', function () use ($pdo) {
    reset_ledger();
    call_at('2025-06-05 10:00:00+00', '0.100000');
    close_ai_period($pdo, '2025-06-01', '2025-06-30', 1, null);
    call_at('2025-06-30 21:00:00+00', '3.000000', ['cur' => 'EUR']);
    call_at('2025-06-30 22:00:00+00', '0.050000');
    call_at('2025-07-01 00:00:00+00', '0.010000');
    $r = rollup_ai_period($pdo, '2025-07-01', '2025-07-31');
    check(($r['calls'] ?? null) === 3 && ($r['late_calls'] ?? null) === 2 && ($r['lines'] ?? null) === 2, 'July: 3 calls, 2 late, a line per currency (got ' . json_encode($r) . ')');
    $eur = q("SELECT call_count, late_calls, amount FROM ai_usage_postings WHERE period_start = '2025-07-01' AND currency = 'EUR'");
    check(count($eur) === 1 && (int) $eur[0]['late_calls'] === 1 && (float) $eur[0]['amount'] === 3.0, 'the EUR late call of 30 June is on its own line');
});
finish();
