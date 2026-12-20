<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(27);
step('a fiscal year', fn () => fiscal_year('2026-01-01'));
$acme = step('customers', fn () => customer('SMOKE Acme'));
$beta = step('customers', fn () => customer('SMOKE beta'));          // lower case on purpose: customers sort case-blind
$gamma = step('customers', fn () => customer('SMOKE Gamma', ['currency' => 'EUR']));
$zed = step('customers', fn () => customer('SMOKE Zed'));
$doc = [];
step('Acme', function () use ($acme, &$doc) {
    $i1 = invoice($acme, '2026-02-01', '2026-03-03', '1000.00');
    $i2 = invoice($acme, '2026-02-02', '2026-03-04', '500.00');
    $i3 = invoice($acme, '2026-02-03', '2026-03-05', '400.00');
    $doc['r1'] = receipt($acme, '2026-02-10', '1200.00', [[$i1, '1000.00']]);            // 200.00 left
    $doc['r2'] = receipt($acme, '2026-02-20', '300.00');                                 // 300.00 left
    $doc['r3'] = receipt($acme, '2026-02-21', '500.00', [[$i2, '500.00']]);              // fully applied
    $doc['cn1'] = credit_note($acme, '2026-02-15', '150.00', [[$i3, '100.00']]);         // 50.00 left
    $doc['cn2'] = credit_note($acme, '2026-02-20', '80.00');                             // 80.00 left
    $doc['cn3'] = credit_note($acme, '2026-02-22', '120.00', [[$i3, '120.00']]);         // fully applied
    $doc['i3'] = $i3;
});
step('beta', function () use ($beta, &$doc) {
    $doc['r4'] = receipt($beta, '2026-01-05', '75.25');                                  // 75.25 left
    $v = receipt($beta, '2026-01-06', '60.00');
    one("SELECT (gl_receipt_void(:r, 28, 'SMOKE bounced')).id", ['r' => $v]);            // void: not listed
    $d = (int) one("INSERT INTO credit_notes (customer_id, issue_date, currency, reason, created_by) VALUES (:c, '2026-01-07', 'USD', 'SMOKE draft', 27) RETURNING id", ['c' => $beta]);
    run("INSERT INTO credit_note_lines (credit_note_id, sort_order, description, quantity, unit_price, income_account_id) VALUES (:n, 1, 'SMOKE', 1, 99, :a)", ['n' => $d, 'a' => account_id('4100')]);   // a draft: not listed
    $x = credit_note($beta, '2026-01-08', '45.00');
    run("UPDATE credit_notes SET status = 'void', voided_at = now(), voided_by = 28, void_reason = 'SMOKE' WHERE id = :n", ['n' => $x]);                                                    // void: not listed
});
step('Gamma (EUR)', function () use ($gamma, &$doc) {
    $ie = invoice($gamma, '2026-03-01', '2026-03-31', '90.00', 'EUR');
    $doc['r5'] = receipt($gamma, '2026-03-05', '130.00', [[$ie, '90.00']], 'EUR');       // 40.00 EUR left
});
step('Zed', fn () => receipt($zed, '2026-03-09', '10.00', [[invoice($zed, '2026-03-08', '2026-04-07', '10.00'), '10.00']]));     // nothing left: Zed is not in it
$num = static fn (string $table, int $id): string => (string) one("SELECT number FROM $table WHERE id = :i", ['i' => $id]);
$view = static fn (string $where = 'true', array $args = []): array => array_map(static fn (array $r): array => [$r['kind'], (int) $r['document_id'], money($r['amount']), money($r['applied']), money($r['unapplied'])],
    q("SELECT kind, document_id, amount, applied, unapplied FROM mcp_unapplied_credits WHERE $where ORDER BY kind, document_id", $args));

echo "== mcp_unapplied_credits\n";
acting(26);
same('the columns', function () { $c = array_column(q("SELECT column_name FROM information_schema.columns WHERE table_name = 'mcp_unapplied_credits'"), 'column_name'); sort($c); return $c; },
    ['amount', 'applied', 'currency', 'customer_id', 'customer_name', 'document_date', 'document_id', 'kind', 'number', 'unapplied']);
same('Acme: two receipts and two credit notes with something left; the fully applied ones are not listed', fn () => $view('customer_id = :c', ['c' => $acme]),
    [['credit_note', $doc['cn1'], '150.00', '100.00', '50.00'], ['credit_note', $doc['cn2'], '80.00', '0.00', '80.00'], ['receipt', $doc['r1'], '1200.00', '1000.00', '200.00'], ['receipt', $doc['r2'], '300.00', '0.00', '300.00']]);
same('beta: the one live receipt; the void receipt, the draft and the void credit note are not listed', fn () => $view('customer_id = :c', ['c' => $beta]), [['receipt', $doc['r4'], '75.25', '0.00', '75.25']]);
same('a row carries the document\'s number, date, customer and currency', fn () => array_map(static fn ($v) => is_string($v) ? trim($v) : $v, q('SELECT number, document_date, customer_id, customer_name, currency FROM mcp_unapplied_credits WHERE kind = :k AND document_id = :i', ['k' => 'receipt', 'i' => $doc['r5']])[0] ?? []),
    ['number' => $num('receipts', $doc['r5']), 'document_date' => '2026-03-05', 'customer_id' => $gamma, 'customer_name' => 'SMOKE Gamma', 'currency' => 'EUR']);
same('a credit note\'s date is its issue date and its amount its total', fn () => q("SELECT document_date, amount = (SELECT total FROM credit_notes WHERE id = :i) AS is_total FROM mcp_unapplied_credits WHERE kind = 'credit_note' AND document_id = :i", ['i' => $doc['cn2']]), [['document_date' => '2026-02-20', 'is_total' => true]]);
same('six documents in all; a customer with nothing left is absent', fn () => [(int) one('SELECT count(*) FROM mcp_unapplied_credits'), (int) one('SELECT count(*) FROM mcp_unapplied_credits WHERE customer_id = :c', ['c' => $zed])], [6, 0]);
same('every row: unapplied = amount − applied > 0', fn () => (int) one('SELECT count(*) FROM mcp_unapplied_credits WHERE unapplied <> amount - applied OR unapplied <= 0'), 0);
same('nobody (no acting member) reads no row', function () { acting(''); $n = (int) one('SELECT count(*) FROM mcp_unapplied_credits'); acting(26); return $n; }, 0);
same('it is a security-barrier view, readable by the application and the records server', fn () => [one("SELECT 'security_barrier=true' = ANY (reloptions) FROM pg_class WHERE relname = 'mcp_unapplied_credits'"),
    one("SELECT has_table_privilege('gl_rw', 'mcp_unapplied_credits', 'SELECT') AND has_table_privilege('gl_records_ro', 'mcp_unapplied_credits', 'SELECT')")], [true, true]);

echo "== GET /reports/unapplied-credits as JSON\n";
[$c, $d] = screen(26, '/reports/unapplied-credits');
same('200; report and title', fn () => [$c, $d['report'] ?? null, $d['title'] ?? null], [200, 'unapplied-credits', 'Unapplied credits']);
same('data.rows: by customer (case-blind), then date — Acme\'s four, beta\'s one, Gamma\'s one', fn () => array_map(static fn (array $r): array => [$r['customer_name'], $r['date'], $r['kind'], $r['document_id'], money($r['unapplied'])], $d['data']['rows'] ?? []),
    [['SMOKE Acme', '2026-02-10', 'receipt', $doc['r1'], '200.00'], ['SMOKE Acme', '2026-02-15', 'credit_note', $doc['cn1'], '50.00'], ['SMOKE Acme', '2026-02-20', 'receipt', $doc['r2'], '300.00'], ['SMOKE Acme', '2026-02-20', 'credit_note', $doc['cn2'], '80.00'],
     ['SMOKE beta', '2026-01-05', 'receipt', $doc['r4'], '75.25'], ['SMOKE Gamma', '2026-03-05', 'receipt', $doc['r5'], '40.00']]);
same('a row carries number, customer_id, currency (trimmed), amount and applied; ids are integers', function () use ($d, $doc, $acme, $num) { $r = $d['data']['rows'][0] ?? [];
    return [$r['number'] ?? null, $r['customer_id'] ?? null, $r['document_id'] ?? null, $r['currency'] ?? null, money($r['amount'] ?? null), money($r['applied'] ?? null)]; }, [$num('receipts', $doc['r1']), $acme, $doc['r1'], 'USD', '1200.00', '1000.00']);
same('data.totals: one per currency in currency order — EUR 40.00 (1 document), USD 705.25 (5 documents)', fn () => array_map(static fn (array $t): array => [$t['currency'], money($t['unapplied']), $t['documents']], $d['data']['totals'] ?? []), [['EUR', '40.00', 1], ['USD', '705.25', 5]]);
same('…with the amounts and what was applied summed too (USD: 1,805.25 and 1,100.00)', function () use ($d) { $t = $d['data']['totals'][1] ?? []; return [money($t['amount'] ?? null), money($t['applied'] ?? null)]; }, ['1805.25', '1100.00']);
same('tables: one per currency (EUR, USD), each ending in a total row with the unapplied total last', fn () => array_map(static function (array $t): array { $last = end($t['rows']); return [$t['currency'], count($t['rows']), $last['kind'], money(end($last['cells']))]; }, $d['tables'] ?? []),
    [['EUR', 2, 'total', '40.00'], ['USD', 6, 'total', '705.25']]);
same('…a document row names the customer and the document\'s number, shows amount, applied and unapplied, and links to the document', function () use ($d, $doc, $num) { $r = $d['tables'][1]['rows'][0] ?? ['cells' => [], 'url' => null]; $text = implode(' | ', array_map('strval', $r['cells']));
    return [str_contains($text, 'SMOKE Acme'), str_contains($text, $num('receipts', $doc['r1'])), array_map('money', array_slice($r['cells'], -3)), $r['url']]; }, [true, true, ['1200.00', '1000.00', '200.00'], '/receipts/' . $doc['r1']]);
same('…a credit note links to /credit-notes/{id}', function () use ($d, $doc) { foreach ($d['tables'][1]['rows'] ?? [] as $r) { if ($r['url'] === '/credit-notes/' . $doc['cn2']) { return money(end($r['cells'])); } } return 'no such row'; }, '80.00');
same('?customer= narrows the rows, the totals and the tables to that customer', function () use ($beta) { [$c, $d] = screen(26, "/reports/unapplied-credits?customer=$beta");
    return [$c, count($d['data']['rows'] ?? []), array_map(static fn (array $t): array => [$t['currency'], money($t['unapplied'])], $d['data']['totals'] ?? []), count($d['tables'] ?? [])]; }, [200, 1, [['USD', '75.25']], 1]);
same('a customer with nothing left: no rows, no totals, no tables', function () use ($zed) { [$c, $d] = screen(26, "/reports/unapplied-credits?customer=$zed"); return [$c, $d['data']['rows'] ?? null, $d['data']['totals'] ?? null, $d['tables'] ?? null]; }, [200, [], [], []]);

echo "== the page and the file\n";
[$c, $h] = html(26, '/reports/unapplied-credits');
same('the page renders with the title, both currencies\' tables and the figures through the money formatter', fn () => [$c, str_contains($h, 'Unapplied credits'), str_contains($h, $num('receipts', $doc['r2'])), str_contains($h, '705.25'), str_contains($h, '1,805.25'), str_contains($h, 'id="report-usd"'), str_contains($h, 'id="report-eur"')],
    [200, true, true, true, true, true, true]);
same('with nothing to show the page still renders (200) and shows no table', function () use ($zed) { [$c, $h] = html(26, "/reports/unapplied-credits?customer=$zed"); return [$c, str_contains($h, 'id="report-table"'), str_contains($h, 'id="report-empty"')]; }, [200, false, true]);
same('format=csv downloads the same tables (a TOTAL line with 705.25)', function () use ($doc, $num) { $r = req('GET', '/reports/unapplied-credits?format=csv', ['jar' => as_member(28)]);
    return [$r['code'], stripos($r['headers'], 'text/csv') !== false, str_contains($r['body'], $num('credit_notes', $doc['cn1'])), (bool) preg_match('/TOTAL.*705\.25/', $r['body'])]; }, [200, true, true, true]);

echo "== it follows the books\n";
acting(27);
same('applying the rest of a receipt takes it off the list; the total falls to 405.25', function () use ($doc, $acme) {
    $i = invoice($acme, '2026-04-01', '2026-05-01', '300.00'); run('INSERT INTO receipt_applications (receipt_id, invoice_id, amount, applied_by) VALUES (:r, :i, 300, 27)', ['r' => $doc['r2'], 'i' => $i]);
    [$c, $d] = screen(26, '/reports/unapplied-credits'); $usd = array_values(array_filter($d['data']['totals'] ?? [], static fn (array $t): bool => $t['currency'] === 'USD'))[0] ?? [];
    return [count(array_filter($d['data']['rows'] ?? [], static fn (array $r): bool => $r['kind'] === 'receipt' && $r['document_id'] === $doc['r2'])), money($usd['unapplied'] ?? null), $usd['documents'] ?? null]; }, [0, '405.25', 4]);
same('unapplying a credit note puts all of it back (150.00 left on it)', function () use ($doc) {
    run('DELETE FROM credit_applications WHERE credit_note_id = :n AND invoice_id = :i', ['n' => $doc['cn1'], 'i' => $doc['i3']]); acting(26);
    return array_map('money', array_values(q("SELECT applied, unapplied FROM mcp_unapplied_credits WHERE kind = 'credit_note' AND document_id = :n", ['n' => $doc['cn1']])[0] ?? [])); }, ['0.00', '150.00']);

echo "== the other reports are untouched\n";
same('ar-aging and control-check still answer; an unknown report is still a 404', function () { [$a] = screen(26, '/reports/ar-aging'); [$b] = screen(26, '/reports/control-check'); $r = req('GET', '/reports/nope', ['jar' => as_member(26), 'headers' => JSONH]); return [$a, $b, $r['code']]; }, [200, 200, 404]);
done_marker();
