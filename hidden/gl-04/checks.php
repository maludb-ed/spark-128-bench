<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(1);
step('a fiscal year', fn () => fiscal_year('2026-01-01'));
step('the chart', function () {
    add_account('6210', 'SMOKE Cloud', 'expense', 'operating', '6200');
    add_account('6211', 'SMOKE Cloud storage', 'expense', 'operating', '6210');
    add_account('6220', 'SMOKE Licences', 'expense', 'operating', '6200');
    add_account('2110', 'SMOKE State sales tax', 'liability', 'tax', '2100');
    add_account('2120', 'SMOKE City sales tax', 'liability', 'tax', '2100');
    add_account('1510', 'SMOKE Vehicles', 'asset', 'fixed', '1500');
});
step('the books', function () {
    entry('2026-01-01', [['1010', '5000', '0'], ['3000', '0', '5000']], 'SMOKE opening');
    entry('2026-01-05', [['6200', '100', '0'], ['1010', '0', '100']], 'SMOKE software');
    entry('2026-01-06', [['6210', '40', '0'], ['1010', '0', '40']], 'SMOKE cloud');
    entry('2026-02-07', [['6211', '15.50', '0'], ['1010', '0', '15.50']], 'SMOKE storage');
    entry('2026-02-08', [['6220', '200', '0'], ['1010', '0', '200']], 'SMOKE licences');
    entry('2026-03-01', [['1010', '30', '0'], ['6220', '0', '30']], 'SMOKE licence refund');
    entry('2026-03-02', [['1010', '500', '0'], ['2110', '0', '20'], ['2120', '0', '5.25'], ['4100', '0', '474.75']], 'SMOKE a sale with tax');
    $e = entry('2026-04-01', [['6210', '60', '0'], ['1010', '0', '60']], 'SMOKE posted by mistake');
    one("SELECT (gl_entry_reverse(:e, 1, 'SMOKE wrong account', '2026-04-02')).id", ['e' => $e]);
    entry('2026-04-05', [['6211', '999', '0'], ['1010', '0', '999']], 'SMOKE still a draft', false);
});
/** One account's roll-up row as [own, rollup, depth, descendants]. */
$row = static function (string $code, string $asOf = '2026-12-31'): array {
    $r = q('SELECT own_balance, rollup_balance, depth, descendant_count FROM gl_account_rollup(:d::date) WHERE code = :c', ['d' => $asOf, 'c' => $code]);
    return count($r) !== 1 ? ['rows: ' . count($r)] : [money($r[0]['own_balance']), money($r[0]['rollup_balance']), (int) $r[0]['depth'], (int) $r[0]['descendant_count']];
};

echo "== gl_account_rollup(p_as_of)\n";
same('a leaf two levels down (6211): own 15.50, roll-up 15.50, depth 2, no descendants', fn () => $row('6211'), ['15.50', '15.50', 2, 0]);
same('the middle account (6210): own 40.00, roll-up 55.50, depth 1, one descendant', fn () => $row('6210'), ['40.00', '55.50', 1, 1]);
same('its sibling (6220): own 170.00 after the refund, a leaf', fn () => $row('6220'), ['170.00', '170.00', 1, 0]);
same('the top (6200): own 100.00, roll-up 325.50 over three descendants at two levels', fn () => $row('6200'), ['100.00', '325.50', 0, 3]);
same('a credit-normal parent with nothing of its own (2100): roll-up 25.25 from its two children', fn () => $row('2100'), ['0.00', '25.25', 0, 2]);
same('…its children are positive in the credit-normal sense (2110: 20.00)', fn () => $row('2110'), ['20.00', '20.00', 1, 0]);
same('an account with no parent and no child (1010): roll-up = own = 5,174.50', fn () => $row('1010'), ['5174.50', '5174.50', 0, 0]);
same('a parent whose only child never moved (1500): zeros, one descendant', fn () => $row('1500'), ['0.00', '0.00', 0, 1]);
same('as of 31 January only what was posted by then: 6200 own 100.00, roll-up 140.00', fn () => $row('6200', '2026-01-31'), ['100.00', '140.00', 0, 3]);
same('…and 6211, untouched by then, is still listed with zeros', fn () => $row('6211', '2026-01-31'), ['0.00', '0.00', 2, 0]);
same('an entry later reversed counts on the day between (1 April: 6210 own 100.00, 6200 roll-up 385.50)', fn () => [$row('6210', '2026-04-01'), $row('6200', '2026-04-01')], [['100.00', '115.50', 1, 1], ['100.00', '385.50', 0, 3]]);
same('…and nets out from its reversal on (2 April: 325.50); the draft never counts', fn () => $row('6200', '2026-04-02'), ['100.00', '325.50', 0, 3]);
same('one row per account of the chart, in code order', function () {
    $codes = array_column(q("SELECT code FROM gl_account_rollup('2026-12-31')"), 'code'); $sorted = $codes; sort($sorted, SORT_STRING);
    return [count($codes) === (int) one('SELECT count(*) FROM accounts'), $codes === $sorted, count($codes) === count(array_unique($codes))]; }, [true, true, true]);
same('the columns carry the account (name, type, parent)', fn () => q("SELECT name, account_type, parent_id = (SELECT id FROM accounts WHERE code = '6210') AS under_6210 FROM gl_account_rollup('2026-12-31') WHERE code = '6211'"),
    [['name' => 'SMOKE Cloud storage', 'account_type' => 'expense', 'under_6210' => true]]);
same('every account\'s own_balance is its gl_account_balance', fn () => (int) one("SELECT count(*) FROM gl_account_rollup('2026-12-31') r WHERE r.own_balance <> gl_account_balance(r.account_id, '2026-12-31')"), 0);
same('per type, the top-level roll-ups add up to the sum of every own balance', fn () => (int) one("SELECT count(*) FROM (SELECT account_type, sum(rollup_balance) FILTER (WHERE depth = 0) AS tops, sum(own_balance) AS owns
    FROM gl_account_rollup('2026-12-31') GROUP BY account_type) t WHERE tops IS DISTINCT FROM owns"), 0);
same('the date defaults to today', fn () => (int) one('SELECT count(*) FROM gl_account_rollup() a FULL JOIN gl_account_rollup(current_date) b USING (account_id) WHERE a.rollup_balance IS DISTINCT FROM b.rollup_balance OR a.own_balance IS DISTINCT FROM b.own_balance'), 0);
same('an archived account is still listed', function () { run("UPDATE accounts SET archived_at = now() WHERE code = '1510'"); return (int) one("SELECT count(*) FROM gl_account_rollup('2026-12-31') WHERE code IN ('1510', '1500')"); }, 2);
same('nobody (no acting member) gets no rows', function () { acting(''); $n = (int) one("SELECT count(*) FROM gl_account_rollup('2026-12-31')"); acting(1); return $n; }, 0);
same('the viewer (reports.view) gets every row', function () { acting(26); $n = (int) one("SELECT count(*) FROM gl_account_rollup('2026-12-31')"); acting(1); return $n === (int) one('SELECT count(*) FROM accounts'); }, true);
same('the read role of the records server may execute it too', fn () => one("SELECT has_function_privilege('gl_records_ro', 'gl_account_rollup(date)', 'EXECUTE')"), true);

echo "== the chart screen\n";
$id = static fn (string $code): int => account_id($code);
$find = static function (array $data, string $code): array { foreach ($data['accounts'] ?? [] as $a) { if ($a['code'] === $code) { return $a; } } return []; };
[$c, $d] = screen(26, '/accounts/?as_of=2026-12-31');
same('GET /accounts/ as JSON: 6200 carries rollup_balance 325.50, descendant_count 3, depth 0 beside its own balance 100.00', function () use ($c, $d, $find) { $a = $find($d, '6200');
    return [$c, money($a['rollup_balance'] ?? null), $a['descendant_count'] ?? null, $a['depth'] ?? null, money($a['balance'] ?? null)]; }, [200, '325.50', 3, 0, '100.00']);
same('…6211 carries 15.50, 0, 2 and 2100 carries 25.25, 2, 0', function () use ($d, $find) { $a = $find($d, '6211'); $b = $find($d, '2100');
    return [money($a['rollup_balance'] ?? null), $a['descendant_count'] ?? null, $a['depth'] ?? null, money($b['rollup_balance'] ?? null), $b['descendant_count'] ?? null, $b['depth'] ?? null]; }, ['15.50', 0, 2, '25.25', 2, 0]);
same('the as_of filter moves the roll-up with the balance (31 Jan: 140.00)', function () use ($find) { [$c, $d] = screen(26, '/accounts/?as_of=2026-01-31'); return [$c, money($find($d, '6200')['rollup_balance'] ?? null)]; }, [200, '140.00']);
same('a search that hides the children leaves the parent\'s roll-up whole (q=6200: 325.50)', function () use ($find) { [$c, $d] = screen(26, '/accounts/?as_of=2026-12-31&q=6200');
    return [$c, count($d['accounts'] ?? []), money($find($d, '6200')['rollup_balance'] ?? null)]; }, [200, 1, '325.50']);
same('GET /accounts/{id} as JSON: the account and its children carry the three keys', function () use ($id) { [$c, $d] = screen(26, '/accounts/' . $id('6200'));
    $kids = []; foreach ($d['children'] ?? [] as $k) { $kids[$k['code']] = [money($k['rollup_balance'] ?? null), $k['descendant_count'] ?? null, $k['depth'] ?? null]; } ksort($kids);
    return [$c, money($d['account']['rollup_balance'] ?? null), $d['account']['descendant_count'] ?? null, $d['account']['depth'] ?? null, $kids]; },
    [200, '325.50', 3, 0, ['6210' => ['55.50', 1, 1], '6220' => ['170.00', 0, 1]]]);
[$c, $page] = html(26, '/accounts/?as_of=2026-12-31');
$after = static function (string $html, string $needle, int $len = 500): ?string { $p = strpos($html, $needle); return $p === false ? null : substr($html, $p, $len); };
same('the page: the 6200 card shows its roll-up (325.50) in #account-card-{id}-rollup', fn () => [$c, str_contains((string) $after($page, 'id="account-card-' . $id('6200') . '-rollup"'), '325.50')], [200, true]);
same('…the 2100 card shows 25.25 and the 6210 card 55.50', fn () => [str_contains((string) $after($page, 'id="account-card-' . $id('2100') . '-rollup"'), '25.25'), str_contains((string) $after($page, 'id="account-card-' . $id('6210') . '-rollup"'), '55.50')], [true, true]);
same('…a card without descendants has no roll-up line (1010, 6211, 6220)', fn () => [str_contains($page, 'id="account-card-' . $id('1010') . '-rollup"'), str_contains($page, 'id="account-card-' . $id('6211') . '-rollup"'), str_contains($page, 'id="account-card-' . $id('6220') . '-rollup"')], [false, false, false]);
same('…every card still shows its own balance (6200: 100.00)', fn () => str_contains((string) $after($page, 'id="account-card-' . $id('6200') . '-balance"', 200), '100.00'), true);
same('the filter\'s HTMX swap (HX-Target: accounts-results) is still a fragment and carries the roll-up line', function () use ($id, $after) {
    [$c, $frag] = html(26, '/accounts/?as_of=2026-12-31&type=expense', ['HX-Request: true', 'HX-Target: accounts-results']);
    return [$c, str_contains($frag, '<html'), str_contains((string) $after($frag, 'id="account-card-' . $id('6200') . '-rollup"'), '325.50')]; }, [200, false, true]);

echo "== moving an account\n";
same('6220 moved under 6210: 6210 rolls up 225.50 over two descendants, 6220 is at depth 2, 6200 still 325.50', function () use ($row) {
    run("UPDATE accounts SET parent_id = (SELECT id FROM accounts WHERE code = '6210') WHERE code = '6220'");
    return [$row('6210'), $row('6220'), $row('6200')]; }, [['40.00', '225.50', 1, 2], ['170.00', '170.00', 2, 0], ['100.00', '325.50', 0, 3]]);
done_marker();
