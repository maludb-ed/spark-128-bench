<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(1);
step('fiscal years', function () { fiscal_year('2026-01-01'); fiscal_year('2027-01-01'); });
step('the books', function () {
    entry('2026-01-02', [['1010', '10000', '0'], ['3000', '0', '10000']], 'SMOKE opening');
    entry('2026-01-15', [['6100', '2000', '0'], ['1010', '0', '2000']], 'SMOKE rent January');
    entry('2026-01-31', [['6400', '10', '0'], ['1010', '0', '10']], 'SMOKE ad, last day of January');
    entry('2026-02-01', [['6400', '20', '0'], ['1010', '0', '20']], 'SMOKE ad, first day of February');
    entry('2026-02-03', [['1010', '1500', '0'], ['4100', '0', '1500']], 'SMOKE services');
    entry('2026-02-10', [['6100', '2000', '0'], ['1010', '0', '2000']], 'SMOKE rent February');
    entry('2026-02-20', [['6200', '300', '0'], ['2200', '0', '300']], 'SMOKE accrued');
    $e = entry('2026-02-25', [['6300', '75', '0'], ['1010', '0', '75']], 'SMOKE posted by mistake');
    one("SELECT (gl_entry_reverse(:e, 1, 'SMOKE wrong vendor', '2026-02-26')).id", ['e' => $e]);
    entry('2026-02-27', [['6100', '999', '0'], ['1010', '0', '999']], 'SMOKE still a draft', false);
    entry('2026-02-28', [['6400', '40', '0'], ['1010', '0', '40']], 'SMOKE ad, last day of February');
    entry('2026-03-01', [['6400', '80', '0'], ['1010', '0', '80']], 'SMOKE ad, first day of March');
    entry('2026-03-05', [['2200', '100', '0'], ['1010', '0', '100']], 'SMOKE accrual paid');
});
$jan = period_id('2026-01'); $feb = period_id('2026-02'); $mar = period_id('2026-03'); $jun = period_id('2026-06'); $next = period_id('2027-01');
/** A period's movement as [code => [opening, debits, credits, closing]]. */
$mv = static function (int $period): array { $out = [];
    foreach (q('SELECT code, opening, debits, credits, closing FROM gl_period_movement(:p)', ['p' => $period]) as $r) { $out[$r['code']] = [money($r['opening']), money($r['debits']), money($r['credits']), money($r['closing'])]; }
    return $out; };

echo "== gl_period_movement(p_period_id)\n";
same('February: seven accounts moved or carried a balance; opening, debits, credits, closing each', fn () => $mv($feb), [
    '1010' => ['7990.00', '1575.00', '2135.00', '7430.00'], '2200' => ['0.00', '0.00', '300.00', '-300.00'], '3000' => ['-10000.00', '0.00', '0.00', '-10000.00'],
    '4100' => ['0.00', '0.00', '1500.00', '-1500.00'], '6100' => ['2000.00', '2000.00', '0.00', '4000.00'], '6200' => ['0.00', '300.00', '0.00', '300.00'],
    '6300' => ['0.00', '75.00', '75.00', '0.00'], '6400' => ['10.00', '60.00', '0.00', '70.00']]);
same('January (the first period): everything opens at zero', fn () => $mv($jan), ['1010' => ['0.00', '10000.00', '2010.00', '7990.00'], '3000' => ['0.00', '0.00', '10000.00', '-10000.00'], '6100' => ['0.00', '2000.00', '0.00', '2000.00'], '6400' => ['0.00', '10.00', '0.00', '10.00']]);
same('the period\'s first and last day belong to it (6400 in February: opens 10.00, 60.00 of debits, closes 70.00)', fn () => $mv($feb)['6400'] ?? null, ['10.00', '60.00', '0.00', '70.00']);
same('March: an account that netted to zero and did not move is gone (6300); one that only carries a balance stays (4100)', fn () => [array_key_exists('6300', $mv($mar)), $mv($mar)['4100'] ?? null, $mv($mar)['2200'] ?? null, $mv($mar)['6400'] ?? null],
    [false, ['-1500.00', '0.00', '0.00', '-1500.00'], ['-300.00', '100.00', '0.00', '-200.00'], ['70.00', '80.00', '0.00', '150.00']]);
same('a quiet period (June) lists the carried balances with no movement', fn () => [count($mv($jun)), $mv($jun)['1010'] ?? null, array_sum(array_map(static fn (array $r): float => (float) $r[1] + (float) $r[2], $mv($jun)))], [7, ['7250.00', '0.00', '0.00', '7250.00'], 0.0]);
same('the next year\'s first period opens with what the last one closed with (no year-end close was run)', fn () => [$mv($next)['6100'] ?? null, $mv($next)['1010'] ?? null], [['4000.00', '0.00', '0.00', '4000.00'], ['7250.00', '0.00', '0.00', '7250.00']]);
same('rows come in code order with the account\'s id, name and type', fn () => q('SELECT code, name, account_type, account_id = (SELECT id FROM accounts a WHERE a.code = m.code) AS id_ok FROM gl_period_movement(:p) m LIMIT 2', ['p' => $feb]),
    [['code' => '1010', 'name' => 'Business checking', 'account_type' => 'asset', 'id_ok' => true], ['code' => '2200', 'name' => 'Payroll liabilities', 'account_type' => 'liability', 'id_ok' => true]]);
same('over all accounts: openings and closings sum to zero, debits equal credits (February: 4,010.00)', fn () => array_map('money', array_values(q('SELECT sum(opening) AS o, sum(closing) AS c, sum(debits) AS d, sum(credits) AS k FROM gl_period_movement(:p)', ['p' => $feb])[0])), ['0.00', '0.00', '4010.00', '4010.00']);
same('every row: closing = opening + debits − credits', fn () => (int) one('SELECT count(*) FROM fiscal_periods p, gl_period_movement(p.id) m WHERE m.closing <> m.opening + m.debits - m.credits'), 0);
same('every closing is the trial balance\'s figure for the period\'s last day (debit − credit)', fn () => (int) one("SELECT count(*) FROM gl_period_movement(:p) m FULL JOIN gl_trial_balance('2026-02-28') t USING (account_id)
    WHERE COALESCE(m.closing, 0) <> COALESCE(t.debit - t.credit, 0)", ['p' => $feb]), 0);
same('an unknown period answers no rows', fn () => (int) one('SELECT count(*) FROM gl_period_movement(987654)'), 0);
same('nobody (no acting member) gets no rows; the viewer gets them', function () use ($feb) { acting(''); $a = (int) one('SELECT count(*) FROM gl_period_movement(:p)', ['p' => $feb]); acting(26); $b = (int) one('SELECT count(*) FROM gl_period_movement(:p)', ['p' => $feb]); acting(1); return [$a, $b]; }, [0, 8]);
same('the read role of the records server may execute it', fn () => one("SELECT has_function_privilege('gl_records_ro', 'gl_period_movement(bigint)', 'EXECUTE')"), true);

echo "== GET /periods/movement.php as JSON\n";
[$c, $d] = screen(26, "/periods/movement.php?id=$feb");
$rowsOf = static function (array $d): array { $out = []; foreach ($d['rows'] ?? [] as $r) { $out[$r['code']] = [money($r['opening']), money($r['debits']), money($r['credits']), money($r['closing'])]; } return $out; };
same('data.rows carries February\'s eight rows with the same figures', fn () => [$c, count($d['rows'] ?? []), $rowsOf($d)['1010'] ?? null, $rowsOf($d)['2200'] ?? null], [200, 8, ['7990.00', '1575.00', '2135.00', '7430.00'], ['0.00', '0.00', '300.00', '-300.00']]);
same('…each row with an integer account_id, its name and type', function () use ($d) { $r = $d['rows'][0] ?? []; return [$r['account_id'] ?? null, $r['code'] ?? null, $r['name'] ?? null, $r['account_type'] ?? null]; }, [account_id('1010'), '1010', 'Business checking', 'asset']);
same('data.totals: opening 0.00, debits 4010.00, credits 4010.00, closing 0.00', fn () => array_map('money', [$d['totals']['opening'] ?? null, $d['totals']['debits'] ?? null, $d['totals']['credits'] ?? null, $d['totals']['closing'] ?? null]), ['0.00', '4010.00', '4010.00', '0.00']);
same('data.type is empty and data.period names the period', fn () => [$d['type'] ?? null, $d['period']['name'] ?? null], ['', '2026-02']);
[$c, $d] = screen(26, "/periods/movement.php?id=$feb&type=expense");
same('type=expense: the four expense accounts only, totals over them (2010.00 / 2435.00 / 75.00 / 4370.00)', fn () => [$c, array_map('strval', array_keys($rowsOf($d))), array_map('money', array_values(array_intersect_key($d['totals'] ?? [], array_flip(['opening', 'debits', 'credits', 'closing'])))), $d['type'] ?? null],
    [200, ['6100', '6200', '6300', '6400'], ['2010.00', '2435.00', '75.00', '4370.00'], 'expense']);
same('type=liability: one row with a negative closing (-300.00)', function () use ($feb, $rowsOf) { [$c, $d] = screen(26, "/periods/movement.php?id=$feb&type=liability"); return [$c, $rowsOf($d)]; }, [200, ['2200' => ['0.00', '0.00', '300.00', '-300.00']]]);
same('a type that is not one of the five is a 422', function () use ($feb) { $r = req('GET', "/periods/movement.php?id=$feb&type=banana", ['jar' => as_member(26), 'headers' => JSONH]); return $r['code']; }, 422);
same('an unknown period is a 404', function () { $r = req('GET', '/periods/movement.php?id=987654', ['jar' => as_member(26), 'headers' => JSONH]); return $r['code']; }, 404);
same('without a session it answers 401 to a JSON caller', function () use ($feb) { $r = req('GET', "/periods/movement.php?id=$feb", ['headers' => JSONH]); return $r['code']; }, 401);

echo "== the fragment\n";
[$c, $h] = html(26, "/periods/movement.php?id=$feb", ['HX-Request: true', 'HX-Target: period-movement']);
$tag = static function (string $html, string $id): string { return preg_match('/<[a-z0-9]+\b[^>]*\bid="' . preg_quote($id, '/') . '"[^>]*>/i', $html, $m) ? $m[0] : ''; };
$rowHtml = static function (string $html, int $accountId): string { return preg_match('/<tr\b[^>]*\bid="period-movement-row-' . $accountId . '"[^>]*>.*?<\/tr>/is', $html, $m) ? $m[0] : ''; };
same('it is a fragment (no <html>, no page shell) whose root is #period-movement', fn () => [$c, stripos($h, '<html') === false, stripos($h, '<body') === false, str_contains($h, 'id="page-content"'), $tag($h, 'period-movement') !== ''], [200, true, true, false, true]);
same('one <tr id="period-movement-row-{account_id}"> per row, eight of them', fn () => [preg_match_all('/<tr\b[^>]*\bid="period-movement-row-\d+"/i', $h), $rowHtml($h, account_id('1010')) !== '', $rowHtml($h, account_id('6300')) !== ''], [8, true, true]);
same('the 1010 row shows its four figures through the money formatter (7,990.00 · 1,575.00 · 2,135.00 · 7,430.00)', function () use ($h, $rowHtml) { $r = $rowHtml($h, account_id('1010'));
    return [str_contains($r, '7,990.00'), str_contains($r, '1,575.00'), str_contains($r, '2,135.00'), str_contains($r, '7,430.00'), str_contains($r, '1010'), str_contains($r, 'Business checking')]; }, [true, true, true, true, true, true]);
same('a credit balance is negative the way the formatter writes it: (10,000.00) on 3000, (300.00) on 2200', fn () => [str_contains($rowHtml($h, account_id('3000')), '(10,000.00)'), str_contains($rowHtml($h, account_id('2200')), '(300.00)')], [true, true]);
same('the totals row #period-movement-totals shows 4,010.00 twice', function () use ($h) { preg_match('/<tr\b[^>]*\bid="period-movement-totals"[^>]*>.*?<\/tr>/is', $h, $m); return substr_count($m[0] ?? '', '4,010.00'); }, 2);
same('the type filter #period-movement-type is a select that asks this endpoint again and swaps #period-movement', function () use ($h, $tag, $feb) { $s = $tag($h, 'period-movement-type');
    return [str_starts_with(strtolower($s), '<select'), (bool) preg_match('/\bname="type"/', $s), (bool) preg_match('/hx-get="\/periods\/movement\.php\?id=' . $feb . '\b/', $s), (bool) preg_match('/hx-target="#period-movement"/', $s)]; }, [true, true, true, true]);
same('…offering every type and the five account types', function () use ($h) { preg_match('/<select\b[^>]*\bid="period-movement-type".*?<\/select>/is', $h, $m); preg_match_all('/<option\b[^>]*\bvalue="([^"]*)"/i', $m[0] ?? '', $o); $v = $o[1]; sort($v); return $v; }, ['', 'asset', 'equity', 'expense', 'income', 'liability']);
[$c, $h2] = html(26, "/periods/movement.php?id=$feb&type=income", ['HX-Request: true', 'HX-Target: period-movement']);
same('type=income: one row (4100), the option selected, still a fragment', function () use ($c, $h2, $rowHtml) { preg_match('/<option\b[^>]*\bvalue="income"[^>]*>/i', $h2, $m);
    return [$c, preg_match_all('/<tr\b[^>]*\bid="period-movement-row-\d+"/i', $h2), $rowHtml($h2, account_id('4100')) !== '', str_contains($m[0] ?? '', 'selected'), stripos($h2, '<html') === false]; }, [200, 1, true, true, true]);
[$c, $h3] = html(26, "/periods/movement.php?id=$jan&type=liability", ['HX-Request: true', 'HX-Target: period-movement']);
same('nothing to show (January, liabilities): #period-movement-empty, no table, the filter still there', fn () => [$c, $tag($h3, 'period-movement-empty') !== '', $tag($h3, 'period-movement-table') !== '', $tag($h3, 'period-movement-type') !== '', $tag($h3, 'period-movement') !== ''], [200, true, false, true, true]);
same('a plain GET (no HTMX headers) answers the same fragment, not a page', function () use ($feb) { [$c, $p] = html(26, "/periods/movement.php?id=$feb"); return [$c, stripos($p, '<html') === false, preg_match_all('/<tr\b[^>]*\bid="period-movement-row-\d+"/i', $p)]; }, [200, true, 8]);
same('the names are escaped (an account called <b>Tricky & Co</b>)', function () use ($mar, $rowHtml) {
    $id = add_account('6950', '<b>Tricky & Co</b>', 'expense', 'other_expense'); entry('2026-03-10', [['6950', '5', '0'], ['1010', '0', '5']], 'SMOKE tricky');
    [$c, $p] = html(26, "/periods/movement.php?id=$mar"); $r = $rowHtml($p, $id);
    return [$c, $r !== '', str_contains($r, '<b>Tricky'), str_contains($r, '&lt;b&gt;Tricky &amp; Co&lt;/b&gt;')]; }, [200, true, false, true]);

echo "== the period's page\n";
[$c, $page] = html(26, "/periods/$feb");
same('/periods/{id} holds #period-movement, which loads the fragment by HTMX (hx-get on this endpoint, hx-trigger load)', function () use ($c, $page, $tag, $feb) { $s = $tag($page, 'period-movement');
    return [$c, (bool) preg_match('/hx-get="\/periods\/movement\.php\?id=' . $feb . '\b/', $s), (bool) preg_match('/hx-trigger="[^"]*\bload\b/', $s)]; }, [200, true, true]);
same('…and the page is otherwise what it was (the checklist and the facts are there)', fn () => [str_contains($page, 'id="period-view-checklist"'), str_contains($page, 'id="period-view-facts"')], [true, true]);
done_marker();
