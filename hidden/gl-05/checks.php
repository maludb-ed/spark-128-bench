<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(27);
step('a fiscal year', fn () => fiscal_year('2026-01-01'));
$A = step('customers', fn () => customer('SMOKE Acme'));
$Bc = step('customers', fn () => customer('SMOKE Beta'));
$C = step('customers', fn () => customer('SMOKE Cash Only'));
$D = step('customers', fn () => customer('SMOKE Delta'));
$limit = static fn (int $c, ?string $v) => run('UPDATE customers SET credit_limit = :v WHERE id = :c', ['v' => $v, 'c' => $c]);
$issue = 'SELECT (gl_invoice_issue(:i, 27)).id';
$draft = static fn (int $c, string $amount, string $date = '2026-03-01'): int => invoice_draft($c, $date, '2026-12-31', [['SMOKE work', 1, $amount, '4100']]);
$status = static fn (int $i): array => array_values(q('SELECT status, number IS NULL AS unnumbered, journal_entry_id IS NULL AS unposted FROM invoices WHERE id = :i', ['i' => $i])[0]);
/** Issue for real (no surrounding transaction): true when issued, the refusal's text otherwise. */
$try = static function (int $i) use ($issue): bool|string { try { one($issue, ['i' => $i]); return true; } catch (Throwable $e) { return 'refused: ' . $e->getMessage(); } };

echo "== the column\n";
same('customers.credit_limit exists, numeric(14,2), nullable, NULL for an existing customer', fn () => [q("SELECT data_type, numeric_precision, numeric_scale, is_nullable FROM information_schema.columns WHERE table_name = 'customers' AND column_name = 'credit_limit'"),
    one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $A])], [[['data_type' => 'numeric', 'numeric_precision' => 14, 'numeric_scale' => 2, 'is_nullable' => 'YES']], null]);
check('a negative limit is refused by the table', fn () => refused('UPDATE customers SET credit_limit = -0.01 WHERE id = :c', ['c' => $A], '') === true);
check('zero is a valid limit', function () use ($limit, $C) { $limit($C, '0'); return money(one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $C])) === '0.00'; });

echo "== issuing against a limit of 1,000.00\n";
step('limit', fn () => $limit($A, '1000.00'));
$a1 = step('invoice', fn () => $draft($A, '600.00'));
same('600.00 with nothing owed is issued', fn () => [$try($a1), $status($a1)[0]], [true, 'issued']);
$a2 = step('invoice', fn () => $draft($A, '400.01'));
check('400.01 more (600.00 owed) is refused, and the sentence says "credit limit"', fn () => refused($issue, ['i' => $a2], 'credit limit'));
check('…the sentence names the customer', fn () => refused($issue, ['i' => $a2], 'SMOKE Acme'));
same('…the refused invoice is still a draft with no number and no journal entry, and no invoice number was used up', function () use ($try, $a2, $status) {
    $before = one("SELECT next_value FROM document_sequences WHERE kind = 'invoice'"); $r = $try($a2);
    return [is_string($r), $status($a2), one("SELECT next_value FROM document_sequences WHERE kind = 'invoice'") === $before]; }, [true, ['draft', true, true], true]);
$a3 = step('invoice', fn () => $draft($A, '400.00'));
same('exactly up to the limit (600.00 + 400.00) is issued', fn () => [$try($a3), $status($a3)[0]], [true, 'issued']);
$a4 = step('invoice', fn () => $draft($A, '0.01'));
check('one cent more is refused', fn () => refused($issue, ['i' => $a4], 'credit limit'));

echo "== what frees room\n";
step('a receipt of 300.00 applied', fn () => receipt($A, '2026-03-05', '300.00', [[$a1, '300.00']]));
$a5 = step('invoice', fn () => $draft($A, '300.01'));
check('after 300.00 is paid, 300.01 is still too much', fn () => refused($issue, ['i' => $a5], 'credit limit'));
$a6 = step('invoice', fn () => $draft($A, '300.00'));
same('…and 300.00 is issued', fn () => [$try($a6), $status($a6)[0]], [true, 'issued']);
step('a credit note of 250.00 applied', fn () => credit_note($A, '2026-03-06', '250.00', [[$a3, '250.00']]));
$a7 = step('invoice', fn () => $draft($A, '250.00'));
same('a credit note applied to an open invoice frees its amount (250.00 issued)', fn () => [$try($a7), $status($a7)[0]], [true, 'issued']);
step('void', fn () => one("SELECT (gl_invoice_void(:i, 28, 'SMOKE issued twice')).id", ['i' => $a7]));
$a8 = step('invoice', fn () => $draft($A, '250.00'));
same('a voided invoice no longer counts (250.00 issued again)', fn () => [$try($a8), $status($a8)[0]], [true, 'issued']);
step('write-off', fn () => one("SELECT (gl_invoice_write_off(:i, 28, 'SMOKE uncollectable', '2026-03-20')).id", ['i' => $a8]));
$a9 = step('invoice', fn () => $draft($A, '250.00'));
same('a written-off invoice no longer counts (250.00 issued again)', fn () => [$try($a9), $status($a9)[0]], [true, 'issued']);
same('an unapplied receipt frees nothing (still refused)', function () use ($A, $draft, $issue) { receipt($A, '2026-03-21', '500.00'); return refused($issue, ['i' => $draft($A, '10.00')], 'credit limit'); }, true);

echo "== what does not count, and who has no limit\n";
step('limit', fn () => $limit($D, '500.00'));
step('a large draft', fn () => $draft($D, '5000.00'));
$d2 = step('invoice', fn () => $draft($D, '500.00'));
same('another draft of the same customer is not owed: 500.00 against a limit of 500.00 is issued', fn () => [$try($d2), $status($d2)[0]], [true, 'issued']);
$b1 = step('invoice', fn () => $draft($Bc, '1000000.00'));
same('a customer with no limit (NULL) is never stopped', fn () => [$try($b1), $status($b1)[0]], [true, 'issued']);
step('limit', fn () => $limit($Bc, '2000000.00'));
$b2 = step('invoice', fn () => $draft($Bc, '999999.99'));
same('another customer\'s debts do not count against this one', fn () => [$try($b2), $status($b2)[0]], [true, 'issued']);
$c1 = step('invoice', fn () => $draft($C, '1.00'));
check('a limit of zero stops every invoice', fn () => refused($issue, ['i' => $c1], 'credit limit'));
same('a limit may be lowered below what is owed; it only stops the next invoice', function () use ($limit, $D, $draft, $issue) { $limit($D, '100.00'); return [money(one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $D])), refused($issue, ['i' => $draft($D, '1.00')], 'credit limit')]; }, ['100.00', true]);
same('…and taking the limit away lets it through', function () use ($limit, $D, $draft, $try) { $limit($D, null); return $try($draft($D, '1.00')); }, true);

echo "== mcp_customers\n";
same('the view keeps its columns in their order and adds credit_limit, credit_available at the end', fn () => array_column(q("SELECT column_name FROM information_schema.columns WHERE table_name = 'mcp_customers' ORDER BY ordinal_position"), 'column_name'),
    ['customer_id', 'name', 'legal_name', 'email', 'phone', 'billing_address', 'shipping_address', 'tax_id', 'terms_days', 'currency', 'income_account_id', 'tax_rate_id', 'member_id', 'notes', 'archived_at', 'created_at', 'updated_at',
     'balance_due', 'open_invoices', 'last_invoiced_on', 'credit_limit', 'credit_available']);
same('Acme: limit 1,000.00, owed 1,000.00, nothing available', function () use ($A) { $r = q('SELECT credit_limit, balance_due, credit_available FROM mcp_customers WHERE customer_id = :c', ['c' => $A])[0]; return array_map('money', array_values($r)); }, ['1000.00', '1000.00', '0.00']);
same('available goes negative when the limit was lowered under what is owed', function () use ($A, $limit) { $limit($A, '900.00'); $v = money(one('SELECT credit_available FROM mcp_customers WHERE customer_id = :c', ['c' => $A])); $limit($A, '1000.00'); return $v; }, '-100.00');
same('no limit: both are NULL', fn () => array_values(q('SELECT credit_limit, credit_available FROM mcp_customers WHERE customer_id = :c', ['c' => $D])[0]), [null, null]);
same('the viewer (parties.view) reads them; nobody reads no row', function () use ($A) { acting(26); $v = money(one('SELECT credit_limit FROM mcp_customers WHERE customer_id = :c', ['c' => $A])); acting(''); $n = (int) one('SELECT count(*) FROM mcp_customers'); acting(27); return [$v, $n]; }, ['1000.00', 0]);
same('the view is still a security barrier and readable by the two roles', fn () => [one("SELECT 'security_barrier=true' = ANY (reloptions) FROM pg_class WHERE relname = 'mcp_customers'"), one("SELECT has_table_privilege('gl_records_ro', 'mcp_customers', 'SELECT') AND has_table_privilege('gl_rw', 'mcp_customers', 'SELECT')")], [true, true]);

echo "== the customer screens\n";
[$c, $b] = act(27, '/customers/save.php', ['name' => 'SMOKE Echo', 'credit_limit' => '2,500.00']);
$E = (int) ($b['data']['record_id'] ?? $b['record_id'] ?? 0);
if ($E === 0) { $E = (int) one("SELECT id FROM customers WHERE name = 'SMOKE Echo'"); }
same('customer_save with credit_limit "2,500.00" adds the customer with a limit of 2500.00', fn () => [$c, money(one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $E]))], [200, '2500.00']);
same('GET /customers/{id} as JSON carries credit_limit and credit_available', function () use ($E) { [$c, $d] = screen(27, "/customers/$E"); return [$c, money($d['customer']['credit_limit'] ?? null), money($d['customer']['credit_available'] ?? null)]; }, [200, '2500.00', '2500.00']);
same('a save that leaves credit_limit out keeps it (only the phone changes)', function () use ($E) { [$c] = act(27, '/customers/save.php', ['customer' => $E, 'phone' => '555 0100']); return [$c, money(one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $E])), one('SELECT phone FROM customers WHERE id = :c', ['c' => $E])]; }, [200, '2500.00', '555 0100']);
same('"abc" is refused with a field error on credit_limit and changes nothing', function () use ($E) { [$c, $b] = act(27, '/customers/save.php', ['customer' => $E, 'credit_limit' => 'abc']); return [$c, isset(err_fields($b)['credit_limit']), money(one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $E]))]; }, [422, true, '2500.00']);
same('a negative limit is refused with a field error on credit_limit', function () use ($E) { [$c, $b] = act(27, '/customers/save.php', ['customer' => $E, 'credit_limit' => '-5']); return [$c, isset(err_fields($b)['credit_limit']), money(one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $E]))]; }, [422, true, '2500.00']);
same('"0" stores a limit of zero', function () use ($E) { [$c] = act(27, '/customers/save.php', ['customer' => $E, 'credit_limit' => '0']); return [$c, money(one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $E]))]; }, [200, '0.00']);
same('an empty credit_limit removes the limit', function () use ($E) { [$c] = act(27, '/customers/save.php', ['customer' => $E, 'credit_limit' => '']); return [$c, one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $E])]; }, [200, null]);
same('the viewer still may not save a customer', function () use ($E) { [$c] = act(26, '/customers/save.php', ['customer' => $E, 'credit_limit' => '1']); return [$c, one('SELECT credit_limit FROM customers WHERE id = :c', ['c' => $E])]; }, [403, null]);
step('limit', fn () => act(27, '/customers/save.php', ['customer' => $E, 'credit_limit' => '750.5']));
same('the edit form has a credit_limit field filled with the stored value', function () use ($E) { [$c, $h] = html(27, "/customers/$E/edit"); return [$c, preg_match('/<input[^>]*name="credit_limit"[^>]*>/', $h, $m), str_contains($m[0] ?? '', 'value="750.50"')]; }, [200, 1, true]);
same('the add form has an empty credit_limit field', function () { [$c, $h] = html(27, '/customers/new'); return [$c, preg_match('/<input[^>]*name="credit_limit"[^>]*>/', $h, $m), (bool) preg_match('/value="[^"]+"/', $m[0] ?? '')]; }, [200, 1, false]);
$e1 = step('invoice', fn () => $draft($E, '750.51'));
same('invoice_issue over the limit answers 422 in the database\'s words and the invoice stays a draft', function () use ($e1, $status) { [$c, $b] = act(27, '/invoices/issue.php', ['invoice' => $e1]); return [$c, stripos(err_message($b), 'credit limit') !== false, $status($e1)[0]]; }, [422, true, 'draft']);
$e2 = step('invoice', fn () => $draft($E, '750.50'));
same('invoice_issue up to the limit answers 200 and issues it', function () use ($e2, $status) { [$c] = act(27, '/invoices/issue.php', ['invoice' => $e2]); return [$c, $status($e2)[0]]; }, [200, 'issued']);
same('…after which nothing is available', fn () => money(one('SELECT credit_available FROM mcp_customers WHERE customer_id = :c', ['c' => $E])), '0.00');
done_marker();
