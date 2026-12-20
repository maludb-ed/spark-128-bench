<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(1);
step('a fiscal year', fn () => fiscal_year('2026-01-01'));
$acme = step('a customer', fn () => customer('SMOKE Acme'));
step('the books', function () use ($acme) {
    entry('2026-01-02', [['1010', '100', '0'], ['3000', '0', '100']], 'SMOKE owner puts in 100');
    entry('2026-01-03', [['6900', '0.40', '0'], ['1010', '0', '0.40']], 'SMOKE a small expense');
    entry('2026-02-10', [['1010', '50', '0'], ['4100', '0', '50']], 'SMOKE February services');
    entry('2026-03-04', [['4100', '0.40', '0'], ['1010', '0', '0.40']], 'SMOKE a rounding refund to a customer');
    entry('2026-03-09', [['6100', '0.75', '0'], ['1010', '0', '0.75']], 'SMOKE a small charge');
    entry('2026-04-02', [['1010', '10', '0'], ['4100', '0', '10']], 'SMOKE April services');
    entry('2026-04-03', [['1010', '0.25', '0'], ['6100', '0', '0.25']], 'SMOKE a small refund from the landlord');
});
step('the customer', function () use ($acme) {
    acting(27);
    invoice($acme, '2026-05-05', '2026-06-04', '10.00');
    receipt($acme, '2026-05-10', '10.50');
    invoice($acme, '2026-06-01', '2026-07-01', '20.00');
    acting(1);
});
$sql = static fn (string $q, array $a = []): string => money(one($q, $a));

echo "== profit and loss\n";
[$c, $pl] = screen(26, '/statements/pl?from=2026-03-01&to=2026-03-31');
same('March: total income is -0.40 (a 0.40 debit on an income account)', fn () => [$c, money($pl['data']['income_total'] ?? null)], [200, '-0.40']);
same('March: net income is -1.15 and equals the database\'s gl_net_income', fn () => [money($pl['data']['net_income'] ?? null), money($pl['data']['net_check'] ?? null), $sql("SELECT gl_net_income('2026-03-01', '2026-03-31')")], ['-1.15', '-1.15', '-1.15']);
same('March: the table\'s "Net income" row shows -1.15', function () use ($pl) { foreach ($pl['table']['rows'] ?? [] as $r) { if (($r['cells'][1] ?? '') === 'Net income') { return money($r['cells'][2]); } } return 'no such row'; }, '-1.15');
[$c, $pl] = screen(26, '/statements/pl?from=2026-04-01&to=2026-04-30');
same('April: total expenses are -0.25 (a refund) and net income is 10.25', fn () => [$c, money($pl['data']['expense_total'] ?? null), money($pl['data']['net_income'] ?? null), money($pl['data']['net_check'] ?? null)], [200, '-0.25', '10.25', '10.25']);
[$c, $pl] = screen(26, '/statements/pl?from=2026-03-01&to=2026-03-31&compare=previous');
same('March against February: income -0.40 against 50.00 is a variance of -50.40 (-100.8%)', function () use ($pl) {
    $r = array_values(array_filter($pl['data']['income'] ?? [], static fn (array $x): bool => $x['code'] === '4100'))[0] ?? [];
    return [money($r['amount'] ?? null), money($r['prior'] ?? null), money($r['variance'] ?? null), $r['pct'] ?? null]; }, ['-0.40', '50.00', '-50.40', '-100.8']);
same('…and net income -1.15 against 50.00 is a variance of -51.15', fn () => [money($pl['data']['net_income'] ?? null), money($pl['data']['net_prior'] ?? null), money($pl['data']['net_variance'][0] ?? null)], ['-1.15', '50.00', '-51.15']);
[$c, $pl] = screen(26, '/statements/pl?from=2026-01-01&to=2026-12-31');
same('the whole year: income 89.60, expenses 0.90, net 88.70', fn () => [money($pl['data']['income_total'] ?? null), money($pl['data']['expense_total'] ?? null), money($pl['data']['net_income'] ?? null), money($pl['data']['net_check'] ?? null)], ['89.60', '0.90', '88.70', '88.70']);

echo "== balance sheet\n";
[$c, $bs] = screen(26, '/statements/balance-sheet?as_of=2026-01-31');
same('31 Jan: equity totals 99.60 (100.00 put in, current earnings of -0.40) and equals assets', fn () => [$c, money($bs['data']['totals']['equity']['balance'] ?? null), money($bs['data']['totals']['asset']['balance'] ?? null), $bs['data']['holds'] ?? null], [200, '99.60', '99.60', true]);
same('…the database agrees (gl_balance_sheet_check)', fn () => [$sql("SELECT equity FROM gl_balance_sheet_check('2026-01-31')"), $sql("SELECT difference FROM gl_balance_sheet_check('2026-01-31')")], ['99.60', '0.00']);

echo "== a customer's statement\n";
[$c, $cs] = screen(26, "/reports/customer-statement?customer=$acme&from=2026-01-01&to=2026-12-31");
same('invoice 10.00, receipt 10.50, invoice 20.00: the running balance is 10.00, -0.50, 19.50', fn () => [$c, array_map(static fn (array $r): string => money($r['balance']), $cs['data']['rows'] ?? []), money($cs['data']['closing'] ?? null)], [200, ['10.00', '-0.50', '19.50'], '19.50']);
[$c, $cs] = screen(26, "/reports/customer-statement?customer=$acme&from=2026-06-01&to=2026-06-30");
same('from June: opening -0.50, one row, closing 19.50', fn () => [$c, money($cs['data']['opening'] ?? null), count($cs['data']['rows'] ?? []), money($cs['data']['closing'] ?? null)], [200, '-0.50', 1, '19.50']);

echo "== what already worked\n";
[$c, $tb] = screen(26, '/statements/trial-balance?as_of=2026-12-31');
same('the trial balance balances', fn () => [$c, $tb['data']['balanced'] ?? null, money($tb['data']['debit'] ?? null) === money($tb['data']['credit'] ?? null)], [200, true, true]);
[$c, $cf] = screen(26, '/statements/cash-flow?from=2026-01-01&to=2026-12-31');
same('the cash flow ties to the bank: cash at end 158.70, check 0.00', fn () => [$c, money($cf['data']['cash_end'] ?? null), money($cf['data']['check'] ?? null)], [200, '158.70', '0.00']);
done_marker();
