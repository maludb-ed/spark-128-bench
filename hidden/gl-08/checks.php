<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(1);
step('fiscal years', function () { fiscal_year('2026-01-01'); fiscal_year('2027-01-01'); });
step('the books', function () {
    entry('2026-01-02', [['1010', '20000', '0'], ['3000', '0', '20000']], 'SMOKE opening');
    entry('2026-01-10', [['1010', '900', '0'], ['4100', '0', '900']], 'SMOKE January services');
    entry('2026-01-20', [['6100', '2000', '0'], ['1010', '0', '2000']], 'SMOKE January rent');
    entry('2026-02-05', [['1010', '1500', '0'], ['4100', '0', '1500']], 'SMOKE February services');
    entry('2026-02-10', [['6100', '2100', '0'], ['1010', '0', '2100']], 'SMOKE February rent');
    entry('2026-02-12', [['6300', '250', '0'], ['1010', '0', '250']], 'SMOKE a lawyer');
    $e = entry('2026-02-15', [['6200', '80', '0'], ['1010', '0', '80']], 'SMOKE posted by mistake');
    one("SELECT (gl_entry_reverse(:e, 1, 'SMOKE wrong month', '2026-02-16')).id", ['e' => $e]);
    entry('2026-02-20', [['6200', '999', '0'], ['1010', '0', '999']], 'SMOKE still a draft', false);
    entry('2026-03-10', [['6100', '2000', '0'], ['1010', '0', '2000']], 'SMOKE March rent');
});
$P = static fn (string $name): int => period_id($name);
$A = static fn (string $code): int => account_id($code);
$ins = 'INSERT INTO budgets (fiscal_period_id, account_id, amount, created_by) VALUES (:p, :a, :m, 28)';
$bva = static function (string $from, string $to): array { $out = [];
    foreach (q('SELECT code, account_type, budget, actual, variance FROM gl_budget_vs_actual(:f::date, :t::date)', ['f' => $from, 't' => $to]) as $r) { $out[] = [$r['code'], money($r['budget']), money($r['actual']), money($r['variance'])]; }
    return $out; };

echo "== the table and its guard\n";
acting(28);
check('a budget line is inserted by the application\'s role for a period and an expense account', function () use ($ins, $P, $A) { run($ins, ['p' => $P('2026-01'), 'a' => $A('6100'), 'm' => '2000']); return (int) one('SELECT count(*) FROM budgets') === 1; });
check('a second line for the same period and account is refused (one per pair)', fn () => refused($ins, ['p' => $P('2026-01'), 'a' => $A('6100'), 'm' => '1'], ''));
check('a negative amount is refused; zero is accepted', function () use ($ins, $P, $A) { $neg = refused($ins, ['p' => $P('2026-03'), 'a' => $A('6400'), 'm' => '-0.01'], ''); run($ins, ['p' => $P('2026-03'), 'a' => $A('6400'), 'm' => '0']); return $neg === true; });
check('an asset account is refused in words ("income or expense")', fn () => refused($ins, ['p' => $P('2026-01'), 'a' => $A('1010'), 'm' => '5'], 'income or expense'));
check('a liability and an equity account are refused too', fn () => refused($ins, ['p' => $P('2026-01'), 'a' => $A('2100'), 'm' => '5'], 'income or expense') === true && refused($ins, ['p' => $P('2026-01'), 'a' => $A('3000'), 'm' => '5'], 'income or expense') === true);
check('moving a line onto a balance-sheet account by UPDATE is refused as well', fn () => refused('UPDATE budgets SET account_id = :a WHERE fiscal_period_id = :p', ['a' => $A('1010'), 'p' => $P('2026-01')], 'income or expense'));
check('an income account takes a budget', function () use ($ins, $P, $A) { run($ins, ['p' => $P('2026-01'), 'a' => $A('4100'), 'm' => '1000']); return true; });
step('the rest of the budget', function () use ($ins, $P, $A) {
    run($ins, ['p' => $P('2026-02'), 'a' => $A('4100'), 'm' => '1200']);
    run($ins, ['p' => $P('2026-02'), 'a' => $A('6100'), 'm' => '2000']);
    run($ins, ['p' => $P('2026-03'), 'a' => $A('6100'), 'm' => '2000']);
    run($ins, ['p' => $P('2026-02'), 'a' => $A('6200'), 'm' => '300']);
});

echo "== gl_budget_vs_actual(p_from, p_to)\n";
acting(26);
same('February: income first, then expenses by code; variance = actual − budget; an unbudgeted account with an actual is listed', fn () => $bva('2026-02-01', '2026-02-28'),
    [['4100', '1200.00', '1500.00', '300.00'], ['6100', '2000.00', '2100.00', '100.00'], ['6200', '300.00', '0.00', '-300.00'], ['6300', '0.00', '250.00', '250.00']]);
same('the fiscal year: budgets add up over its periods; a zero budget with no actual is still listed (6400)', fn () => $bva('2026-01-01', '2026-12-31'),
    [['4100', '2200.00', '2400.00', '200.00'], ['6100', '6000.00', '6100.00', '100.00'], ['6200', '300.00', '0.00', '-300.00'], ['6300', '0.00', '250.00', '250.00'], ['6400', '0.00', '0.00', '0.00']]);
same('a range that cuts into January: only periods lying wholly inside count as budget (February), the actual is the range\'s own', fn () => $bva('2026-01-15', '2026-02-28'),
    [['4100', '1200.00', '1500.00', '300.00'], ['6100', '2000.00', '4100.00', '2100.00'], ['6200', '300.00', '0.00', '-300.00'], ['6300', '0.00', '250.00', '250.00']]);
same('a period with neither budget nor postings answers no rows', fn () => $bva('2026-09-01', '2026-09-30'), []);
same('the rows carry the account (id, name, type)', fn () => q("SELECT account_id = (SELECT id FROM accounts WHERE code = '6100') AS id_ok, name, account_type FROM gl_budget_vs_actual('2026-02-01', '2026-02-28') WHERE code = '6100'"), [['id_ok' => true, 'name' => 'Rent', 'account_type' => 'expense']]);
same('the actual is the profit and loss of the range (same figures as gl_profit_and_loss)', fn () => (int) one("SELECT count(*) FROM gl_budget_vs_actual('2026-01-01', '2026-12-31') b FULL JOIN gl_profit_and_loss('2026-01-01', '2026-12-31') p USING (account_id) WHERE COALESCE(b.actual, 0) <> COALESCE(p.amount, 0)"), 0);
same('nobody (no acting member) gets no rows', function () { acting(''); $n = (int) one("SELECT count(*) FROM gl_budget_vs_actual('2026-01-01', '2026-12-31')"); acting(26); return $n; }, 0);
same('the records server\'s role may execute it and read mcp_budgets', fn () => one("SELECT has_function_privilege('gl_records_ro', 'gl_budget_vs_actual(date, date)', 'EXECUTE') AND has_table_privilege('gl_records_ro', 'mcp_budgets', 'SELECT')"), true);

echo "== mcp_budgets\n";
same('a line with its period and account named', fn () => array_map(static fn ($v) => is_numeric($v) && str_contains((string) $v, '.') ? money($v) : $v, q("SELECT period_name, code, account_name, account_type, amount, fiscal_period_id = (SELECT id FROM fiscal_periods WHERE name = '2026-02') AS period_ok FROM mcp_budgets WHERE code = '6200'")[0] ?? []),
    ['period_name' => '2026-02', 'code' => '6200', 'account_name' => 'Software and subscriptions', 'account_type' => 'expense', 'amount' => '300.00', 'period_ok' => true]);
same('seven lines for the viewer, none for nobody; a security-barrier view', function () { $n = (int) one('SELECT count(*) FROM mcp_budgets'); acting(''); $z = (int) one('SELECT count(*) FROM mcp_budgets'); acting(26);
    return [$n, $z, one("SELECT 'security_barrier=true' = ANY (reloptions) FROM pg_class WHERE relname = 'mcp_budgets'")]; }, [7, 0, true]);

echo "== GET /budgets/ as JSON\n";
[$c, $d] = screen(26, '/budgets/?period=2026-02');
$rows = static fn (array $d): array => array_map(static fn (array $r): array => [$r['code'], money($r['budget']), money($r['actual']), money($r['variance'])], $d['rows'] ?? []);
$tot = static fn (array $d, string $k): array => array_map('money', [$d['totals'][$k]['budget'] ?? null, $d['totals'][$k]['actual'] ?? null, $d['totals'][$k]['variance'] ?? null]);
same('February: the four rows', fn () => [$c, $rows($d)], [200, [['4100', '1200.00', '1500.00', '300.00'], ['6100', '2000.00', '2100.00', '100.00'], ['6200', '300.00', '0.00', '-300.00'], ['6300', '0.00', '250.00', '250.00']]]);
same('…each row with an integer account_id, a name and a type', function () use ($d) { $r = $d['rows'][0] ?? []; return [$r['account_id'] ?? null, $r['name'] ?? null, $r['account_type'] ?? null]; }, [account_id('4100'), 'Service revenue', 'income']);
same('totals.income 1200.00 / 1500.00 / 300.00', fn () => $tot($d, 'income'), ['1200.00', '1500.00', '300.00']);
same('totals.expense 2300.00 / 2350.00 / 50.00', fn () => $tot($d, 'expense'), ['2300.00', '2350.00', '50.00']);
same('totals.net (income − expense) -1100.00 / -850.00 / 250.00', fn () => $tot($d, 'net'), ['-1100.00', '-850.00', '250.00']);
same('budgets: the period\'s three lines by account code, ids as integers', fn () => array_map(static fn (array $b): array => [$b['period_name'], $b['code'], money($b['amount']), is_int($b['budget_id']), is_int($b['account_id']), is_int($b['fiscal_period_id'])], $d['budgets'] ?? []),
    [['2026-02', '4100', '1200.00', true, true, true], ['2026-02', '6100', '2000.00', true, true, true], ['2026-02', '6200', '300.00', true, true, true]]);
same('period names the range; currency; the viewer may not write', fn () => [$d['period']['from'] ?? null, $d['period']['to'] ?? null, $d['currency'] ?? null, $d['may']['write'] ?? null], ['2026-02-01', '2026-02-28', 'USD', false]);
same('a fiscal year by name (period=FY2026): five rows, net -4100.00 / -3950.00 / 150.00, all seven lines; the controller may write', function () use ($rows, $tot) { [$c, $d] = screen(28, '/budgets/?period=FY2026'); return [$c, count($d['rows'] ?? []), $tot($d, 'net'), count($d['budgets'] ?? []), $d['may']['write'] ?? null]; },
    [200, 5, ['-4100.00', '-3950.00', '150.00'], 7, true]);
same('a period with nothing: no rows, zero totals', function () use ($tot) { [$c, $d] = screen(26, '/budgets/?period=2026-09'); return [$c, $d['rows'] ?? null, $tot($d, 'net')]; }, [200, [], ['0.00', '0.00', '0.00']]);
same('an unknown period is a 422; without a session a JSON caller gets 401', function () { $a = req('GET', '/budgets/?period=2031-01', ['jar' => as_member(26), 'headers' => JSONH]); $b = req('GET', '/budgets/', ['headers' => JSONH]); return [$a['code'], $b['code']]; }, [422, 401]);

echo "== POST /budgets/save.php (budget_save)\n";
$apr = $P('2026-04');
[$c, $b] = act(28, '/budgets/save.php', ['period' => $apr, 'account' => $A('6100'), 'amount' => '2,150.50', 'note' => 'SMOKE the rent goes up']);
$bid = (int) ($b['record_id'] ?? 0);
same('the controller sets a budget: 200, ok, the line\'s id, and the row is there', fn () => [$c, $b['ok'] ?? null, $bid > 0, array_map(static fn ($v) => is_numeric($v) && str_contains((string) $v, '.') ? money($v) : $v, q('SELECT id, amount, note FROM budgets WHERE fiscal_period_id = :p AND account_id = :a', ['p' => $apr, 'a' => $A('6100')])[0] ?? [])],
    [200, true, true, ['id' => $bid, 'amount' => '2150.50', 'note' => 'SMOKE the rent goes up']]);
same('it is logged as budget.save with the period, the amount and the currency', function () use ($bid, $apr) { acting(1); $l = q("SELECT entity_id, period_id, actor_member_id, after FROM activity_log WHERE action = 'budget.save' ORDER BY id DESC LIMIT 1")[0] ?? []; acting(26); $after = json_decode((string) ($l['after'] ?? '{}'), true);
    return [(int) ($l['entity_id'] ?? 0), (int) ($l['period_id'] ?? 0), (int) ($l['actor_member_id'] ?? 0), money($after['amount'] ?? null), $after['currency'] ?? null]; }, [$bid, $apr, 28, '2150.50', 'USD']);
same('saving the same period and account again replaces the amount on the same line', function () use ($apr, $A, $bid) { [$c, $b] = act(28, '/budgets/save.php', ['period' => $apr, 'account' => $A('6100'), 'amount' => '2200']);
    return [$c, (int) ($b['record_id'] ?? 0) === $bid, (int) one('SELECT count(*) FROM budgets WHERE fiscal_period_id = :p', ['p' => $apr]), money(one('SELECT amount FROM budgets WHERE id = :i', ['i' => $bid])), one('SELECT note FROM budgets WHERE id = :i', ['i' => $bid])]; },
    [200, true, 1, '2200.00', 'SMOKE the rent goes up']);
same('the period may be named instead of numbered (period=2026-05); an amount of 0 is a budget', function () use ($A, $P) { [$c] = act(28, '/budgets/save.php', ['period' => '2026-05', 'account' => $A('4100'), 'amount' => '0']);
    return [$c, money(one('SELECT amount FROM budgets WHERE fiscal_period_id = :p AND account_id = :a', ['p' => $P('2026-05'), 'a' => $A('4100')]))]; }, [200, '0.00']);
same('the screen shows what was saved (April: 6100 budget 2200.00, no actual, variance -2200.00)', function () use ($rows) { [$c, $d] = screen(26, '/budgets/?period=2026-04'); return [$c, $rows($d)]; }, [200, [['6100', '2200.00', '0.00', '-2200.00']]]);
$n = static fn (): int => (int) one('SELECT count(*) FROM budgets');
$before = step('counting the lines', $n) ?? 0;
same('"abc" is refused with a field error on amount', function () use ($apr, $A) { [$c, $b] = act(28, '/budgets/save.php', ['period' => $apr, 'account' => $A('6200'), 'amount' => 'abc']); return [$c, isset(err_fields($b)['amount'])]; }, [422, true]);
same('a negative amount is refused with a field error on amount', function () use ($apr, $A) { [$c, $b] = act(28, '/budgets/save.php', ['period' => $apr, 'account' => $A('6200'), 'amount' => '-10']); return [$c, isset(err_fields($b)['amount'])]; }, [422, true]);
same('a missing amount is refused with a field error on amount', function () use ($apr, $A) { [$c, $b] = act(28, '/budgets/save.php', ['period' => $apr, 'account' => $A('6200')]); return [$c, isset(err_fields($b)['amount'])]; }, [422, true]);
same('an unknown period is refused with a field error on period', function () use ($A) { [$c, $b] = act(28, '/budgets/save.php', ['period' => '2031-01', 'account' => $A('6200'), 'amount' => '10']); return [$c, isset(err_fields($b)['period'])]; }, [422, true]);
same('a missing account is refused with a field error on account', function () use ($apr) { [$c, $b] = act(28, '/budgets/save.php', ['period' => $apr, 'amount' => '10']); return [$c, isset(err_fields($b)['account'])]; }, [422, true]);
same('a bank account is refused (422) in the database\'s words', function () use ($apr, $A) { [$c, $b] = act(28, '/budgets/save.php', ['period' => $apr, 'account' => $A('1010'), 'amount' => '10']);
    return [$c, stripos(err_message($b) . ' ' . implode(' ', array_map('strval', err_fields($b))), 'income or expense') !== false]; }, [422, true]);
same('the bookkeeper (no periods.manage) is refused with 403; the viewer too', function () use ($apr, $A) { [$a] = act(27, '/budgets/save.php', ['period' => $apr, 'account' => $A('6200'), 'amount' => '10']); [$b] = act(26, '/budgets/save.php', ['period' => $apr, 'account' => $A('6200'), 'amount' => '10']); return [$a, $b]; }, [403, 403]);
same('a GET is not an action (405) and a POST without the CSRF token is refused', function () use ($apr, $A) { $g = req('GET', '/budgets/save.php', ['jar' => as_member(28), 'headers' => JSONH]);
    $p = req('POST', '/budgets/save.php', ['jar' => as_member(28), 'headers' => JSONH, 'form' => ['period' => $apr, 'account' => $A('6200'), 'amount' => '10']]); return [$g['code'], $p['code'] >= 400 && $p['code'] < 500]; }, [405, true]);
same('none of the refusals wrote a line', fn () => $n() - $before, 0);

echo "== the page\n";
[$c, $h] = html(28, '/budgets/?period=2026-02');
$tr = static function (string $html, string $id): string { return preg_match('/<tr\b[^>]*\bid="' . preg_quote($id, '/') . '"[^>]*>.*?<\/tr>/is', $html, $m) ? $m[0] : ''; };
same('the controller\'s page: #budgets-table with a row per account (#budget-row-{account_id}) showing budget, actual and variance through the money formatter', function () use ($c, $h, $tr, $A) { $r = $tr($h, 'budget-row-' . $A('6100'));
    return [$c, str_contains($h, 'id="budgets-table"'), preg_match_all('/<tr\b[^>]*\bid="budget-row-\d+"/', $h), str_contains($r, '2,000.00'), str_contains($r, '2,100.00'), str_contains($r, '100.00'), str_contains($r, '6100'), str_contains($r, 'Rent')]; },
    [200, true, 4, true, true, true, true, true]);
same('…a negative variance in parentheses on 6200: (300.00)', fn () => str_contains($tr($h, 'budget-row-' . $A('6200')), '(300.00)'), true);
same('…the net row #budgets-net shows (1,100.00), (850.00) and 250.00', function () use ($h, $tr) { $r = $tr($h, 'budgets-net'); return [str_contains($r, '(1,100.00)'), str_contains($r, '(850.00)'), str_contains($r, '250.00')]; }, [true, true, true]);
same('…and the form #budget-form posts to /budgets/save.php with the CSRF token and the fields period, account, amount, note', function () use ($h) { preg_match('/<form\b[^>]*\bid="budget-form"[^>]*>.*?<\/form>/is', $h, $m); $f = $m[0] ?? '';
    return [(bool) preg_match('/<form\b[^>]*action="\/budgets\/save\.php"/', $f), (bool) preg_match('/<form\b[^>]*method="post"/i', $f), str_contains($f, 'name="csrf_token"'), (bool) preg_match('/name="period"/', $f), (bool) preg_match('/name="account"/', $f), (bool) preg_match('/name="amount"/', $f), (bool) preg_match('/name="note"/', $f)]; },
    [true, true, true, true, true, true, true]);
same('the viewer sees the table but no form', function () { [$c, $h] = html(26, '/budgets/?period=2026-02'); return [$c, str_contains($h, 'id="budgets-table"'), str_contains($h, 'id="budget-form"')]; }, [200, true, false]);
same('a period with nothing shows #budgets-empty and no table', function () { [$c, $h] = html(26, '/budgets/?period=2026-09'); return [$c, str_contains($h, 'id="budgets-empty"'), str_contains($h, 'id="budgets-table"')]; }, [200, true, false]);
same('it is a screen of the shell: stamped data-screen="budgets" on #page-content, and the menu links to /budgets/', function () use ($h) { [$c, $s] = html(26, '/statements/');
    return [(bool) preg_match('/id="page-content"[^>]*data-screen="budgets"|data-screen="budgets"[^>]*id="page-content"/', $h), (bool) preg_match('/<a\b[^>]*href="\/budgets\/"/', $s)]; }, [true, true]);
same('opening the screen is logged (screen.view of budgets)', function () { acting(1); $n = (int) one("SELECT count(*) FROM activity_log WHERE action = 'screen.view' AND screen = 'budgets'"); acting(26); return $n > 0; }, true);

echo "== the year-end close leaves the actuals alone\n";
same('after FY2026 is closed (its closing entry moves income and expense to retained earnings) budget vs actual for the year is unchanged', function () use ($bva) {
    acting(28); $before = $bva('2026-01-01', '2026-12-31');
    run("UPDATE fiscal_periods SET status = 'closed' WHERE fiscal_year_id = (SELECT id FROM fiscal_years WHERE name = 'FY2026')");
    run("UPDATE journal_entries SET status = 'void', void_reason = 'SMOKE' WHERE status = 'draft'");
    $closing = one("SELECT (gl_year_close((SELECT id FROM fiscal_years WHERE name = 'FY2026'), 28)).number");
    $after = $bva('2026-01-01', '2026-12-31');
    return [$closing !== null && $closing !== false, $after === $before, $after[1] ?? null, money(one("SELECT gl_account_balance((SELECT id FROM accounts WHERE code = '6100'), '2026-12-31')"))]; },
    [true, true, ['6100', '8200.00', '6100.00', '-2100.00'], '0.00']);
done_marker();
