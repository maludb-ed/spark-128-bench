<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(1);
step('fiscal years', function () { fiscal_year('2026-01-01'); fiscal_year('2027-01-01'); });
step('the books', function () {
    entry('2026-01-02', [['1010', '10000', '0'], ['3000', '0', '10000']], 'SMOKE opening');
    entry('2026-01-10', [['6100', '2000', '0'], ['1010', '0', '2000']], 'SMOKE rent January');
    entry('2026-02-10', [['6000', '1500', '0'], ['2200', '0', '1500']], 'SMOKE wages accrued');
    entry('2026-02-15', [['6100', '500.55', '0', ['department_id' => 5]], ['1010', '0', '500.55']], 'SMOKE storage');
    entry('2026-02-20', [['2200', '600', '0'], ['1010', '0', '600']], 'SMOKE payroll tax paid');
    entry('2026-03-01', [['1010', '250', '0'], ['6100', '0', '250']], 'SMOKE rent refund');
    entry('2026-03-05', [['1010', '3000', '0'], ['4100', '0', '3000']], 'SMOKE services');
    entry('2026-03-20', [['4100', '400', '0'], ['1010', '0', '400']], 'SMOKE refund to a customer');
    $e = entry('2026-04-01', [['6100', '100', '0'], ['1010', '0', '100']], 'SMOKE posted by mistake');
    one("SELECT (gl_entry_reverse(:e, 1, 'SMOKE wrong account', '2026-04-02')).id", ['e' => $e]);
    entry('2026-04-05', [['6100', '999', '0'], ['1010', '0', '999']], 'SMOKE still a draft', false);
    entry('2026-05-01', [['6200', '42.42', '0'], ['1010', '0', '42.42']], 'SMOKE software');
    entry('2027-01-15', [['6100', '100', '0'], ['1010', '0', '100']], 'SMOKE rent next year');
});
/** The running balances of an account's activity, as two-decimal strings. */
$running = static fn (string $code, string $from, string $to, ?int $dept = null): array => array_map(static fn (array $r): string => money($r['running_balance']),
    q('SELECT running_balance FROM gl_account_activity(:a, :f::date, :t::date, :d)', ['a' => account_id($code), 'f' => $from, 't' => $to, 'd' => $dept]));
/** Each row moves the balance by its own amount in the account's normal sense, starting from the opening balance, and ends at the account's balance. */
$consistent = static function (string $code, string $from, string $to, bool $debitNormal): bool|string {
    $prev = (float) one('SELECT gl_account_balance(:a, :d::date - 1)', ['a' => account_id($code), 'd' => $from]);
    $rows = q('SELECT debit, credit, running_balance FROM gl_account_activity(:a, :f::date, :t::date)', ['a' => account_id($code), 'f' => $from, 't' => $to]);
    if ($rows === []) { return 'no rows'; }
    foreach ($rows as $i => $r) {
        $prev += $debitNormal ? (float) $r['debit'] - (float) $r['credit'] : (float) $r['credit'] - (float) $r['debit'];
        if (abs($prev - (float) $r['running_balance']) > 0.004) { return 'row ' . ($i + 1) . ' shows ' . $r['running_balance'] . ', expected ' . money($prev); }
    }
    $end = (float) one('SELECT gl_account_balance(:a, :d::date)', ['a' => account_id($code), 'd' => $to]);
    return abs($prev - $end) < 0.004 ? true : 'ends at ' . money($prev) . ' but the balance is ' . money($end);
};

echo "== an expense account\n";
same('6100 Rent over 2026: the running balance rises with each debit and falls with a credit', fn () => $GLOBALS['r1'] = $running('6100', '2026-01-01', '2026-12-31'), ['2000.00', '2500.55', '2250.55', '2350.55', '2250.55']);
same('its last running balance is the account\'s balance (2,250.55)', fn () => [end($GLOBALS['r1']), balance('6100', '2026-12-31'), raw_net('6100', '2026-12-31')], ['2250.55', '2250.55', '2250.55']) ;
same('from February the opening 2,000.00 is carried: 2,500.55 first', fn () => $running('6100', '2026-02-01', '2026-03-31'), ['2500.55', '2250.55']);
same('one department only (IT): 500.55', fn () => $running('6100', '2026-01-01', '2026-12-31', 5), ['500.55']);
same('an expense account touched once: 42.42', fn () => $running('6200', '2026-01-01', '2026-12-31'), ['42.42']);
same('into the next year the balance carries on: 2,350.55', fn () => $running('6100', '2027-01-01', '2027-12-31'), ['2350.55']);
same('a second expense account (6000 Salaries) shows 1,500.00', fn () => $running('6000', '2026-01-01', '2026-12-31'), ['1500.00']);
check('every expense row moves the balance by debit minus credit and the last row is the balance (6100)', fn () => $consistent('6100', '2026-01-01', '2026-12-31', true));
check('…the same from a mid-year start (6100 from March)', fn () => $consistent('6100', '2026-03-01', '2027-06-30', true));

echo "== the other four types (unchanged)\n";
same('asset 1010: 10,000 then down and up', fn () => $running('1010', '2026-01-01', '2026-03-31'), ['10000.00', '8000.00', '7499.45', '6899.45', '7149.45', '10149.45', '9749.45']);
check('asset rows are consistent with the balance (1010)', fn () => $consistent('1010', '2026-01-01', '2027-12-31', true));
same('liability 2200: 1,500.00 then 900.00', fn () => $running('2200', '2026-01-01', '2026-12-31'), ['1500.00', '900.00']);
check('liability rows are consistent with the balance (2200)', fn () => $consistent('2200', '2026-01-01', '2026-12-31', false));
same('income 4100: 3,000.00 then 2,600.00', fn () => $running('4100', '2026-01-01', '2026-12-31'), ['3000.00', '2600.00']);
check('income rows are consistent with the balance (4100)', fn () => $consistent('4100', '2026-02-01', '2026-12-31', false));
same('equity 3000: 10,000.00', fn () => $running('3000', '2026-01-01', '2026-12-31'), ['10000.00']);

echo "== who may read it\n";
same('a member without reports.view still gets nothing', function () { acting(''); $n = count(q('SELECT 1 FROM gl_account_activity(:a, :f::date, :t::date)', ['a' => account_id('6100'), 'f' => '2026-01-01', 't' => '2026-12-31'])); acting(1); return $n; }, 0);
same('the viewer (reports.view) reads the same five rows', function () use ($running) { acting(26); $r = $running('6100', '2026-01-01', '2026-12-31'); acting(1); return $r; }, ['2000.00', '2500.55', '2250.55', '2350.55', '2250.55']);

echo "== the account page\n";
$id = account_id('6100');
same('GET /accounts/{id} as JSON: the activity carries the same running balances', function () use ($id) {
    [$c, $d] = screen(26, "/accounts/$id?from=2026-01-01&to=2026-12-31");
    return [$c, array_map(static fn (array $r): string => money($r['running_balance']), $d['activity'] ?? [])]; }, [200, ['2000.00', '2500.55', '2250.55', '2350.55', '2250.55']]);
same('…and its CSV ends on 2250.55', function () use ($id) {
    [$c, $body] = html(28, "/accounts/$id?from=2026-01-01&to=2026-12-31&format=csv");
    $lines = array_values(array_filter(array_map('trim', explode("\n", $body)), static fn (string $l): bool => $l !== ''));
    $last = str_getcsv((string) end($lines), ',', '"', '');
    return [$c, money(end($last))]; }, [200, '2250.55']);
done_marker();
