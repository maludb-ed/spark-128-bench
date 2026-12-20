<?php
require __DIR__ . '/kit/lib.php';
seed_cast();
acting(27);
step('a fiscal year', fn () => fiscal_year('2026-01-01'));
$acme = step('customers', fn () => customer('SMOKE Acme'));
$beta = step('customers', fn () => customer('SMOKE Beta'));
$apply = 'INSERT INTO receipt_applications (receipt_id, invoice_id, amount, applied_by) VALUES (:r, :i, :a, 27)';
$inv = static fn (int $id): array => q('SELECT status, total, amount_paid, amount_credited, balance_due FROM invoices WHERE id = :i', ['i' => $id])[0];

echo "== an invoice with no credit (as before)\n";
$i0 = step('invoice', fn () => invoice($acme, '2026-02-01', '2026-03-03', '500.00'));
$r0 = step('receipt', fn () => receipt($acme, '2026-02-10', '900.00'));
check('no credit: applying 500.01 to an invoice of 500.00 is refused as an overpayment', fn () => refused($apply, ['r' => $r0, 'i' => $i0, 'a' => '500.01'], 'overpay'));
check('no credit: applying exactly 500.00 is accepted and the invoice is paid', function () use ($apply, $r0, $i0, $inv) { run($apply, ['r' => $r0, 'i' => $i0, 'a' => '500.00']); $v = $inv($i0); return $v['status'] === 'paid' && money($v['balance_due']) === '0.00'; });

echo "== an invoice of 1,000.00 with a credit note of 300.00 applied\n";
$i1 = step('invoice', fn () => invoice($acme, '2026-02-05', '2026-03-07', '1000.00'));
step('credit note', fn () => credit_note($acme, '2026-02-12', '300.00', [[$i1, '300.00']]));
$r1 = step('receipt', fn () => receipt($acme, '2026-02-20', '1000.00'));
check('applying the full 1,000.00 is refused as an overpayment', fn () => refused($apply, ['r' => $r1, 'i' => $i1, 'a' => '1000.00'], 'overpay'));
check('applying 700.01 (one cent over what is owed) is refused', fn () => refused($apply, ['r' => $r1, 'i' => $i1, 'a' => '700.01'], 'overpay'));
check('the refusal says the invoice is owed 700.00', fn () => refused($apply, ['r' => $r1, 'i' => $i1, 'a' => '950.00'], 'is owed 700.00'));
check('applying exactly 700.00 is accepted', function () use ($apply, $r1, $i1) { run($apply, ['r' => $r1, 'i' => $i1, 'a' => '700.00']); return true; });
same('…and the invoice is paid: paid 700.00, credited 300.00, balance 0.00', function () use ($inv, $i1) { $v = $inv($i1); return [$v['status'], money($v['amount_paid']), money($v['amount_credited']), money($v['balance_due'])]; }, ['paid', '700.00', '300.00', '0.00']);

echo "== changing an application that exists\n";
$i2 = step('invoice', fn () => invoice($beta, '2026-03-01', '2026-03-31', '1000.00'));
step('credit note', fn () => credit_note($beta, '2026-03-02', '250.00', [[$i2, '250.00']]));
$r2 = step('receipt', fn () => receipt($beta, '2026-03-05', '900.00', [[$i2, '400.00']]));
$upd = 'UPDATE receipt_applications SET amount = :a WHERE receipt_id = :r AND invoice_id = :i';
check('raising the application from 400.00 to 750.01 is refused', fn () => refused($upd, ['a' => '750.01', 'r' => $r2, 'i' => $i2], 'overpay'));
check('raising it to exactly 750.00 is accepted and the invoice is paid', function () use ($upd, $r2, $i2, $inv) { run($upd, ['a' => '750.00', 'r' => $r2, 'i' => $i2]); $v = $inv($i2); return $v['status'] === 'paid' && money($v['balance_due']) === '0.00'; });

echo "== two receipts on one credited invoice\n";
$i3 = step('invoice', fn () => invoice($beta, '2026-03-10', '2026-04-09', '600.00'));
step('credit note', fn () => credit_note($beta, '2026-03-11', '100.00', [[$i3, '100.00']]));
$r3a = step('receipt', fn () => receipt($beta, '2026-03-12', '200.00', [[$i3, '200.00']]));
$r3b = step('receipt', fn () => receipt($beta, '2026-03-13', '400.00'));
check('with 200.00 paid and 100.00 credited on 600.00, a second receipt of 300.01 is refused', fn () => refused($apply, ['r' => $r3b, 'i' => $i3, 'a' => '300.01'], 'overpay'));
same('…and 300.00 settles it', function () use ($apply, $r3b, $i3, $inv) { run($apply, ['r' => $r3b, 'i' => $i3, 'a' => '300.00']); $v = $inv($i3); return [$v['status'], money($v['balance_due'])]; }, ['paid', '0.00']);

echo "== a credit that arrives between two receipts\n";
$i4 = step('invoice', fn () => invoice($acme, '2026-04-01', '2026-05-01', '1000.00'));
$r4 = step('receipt', fn () => receipt($acme, '2026-04-03', '400.00', [[$i4, '400.00']]));
step('credit note', fn () => credit_note($acme, '2026-04-05', '500.00', [[$i4, '500.00']]));
$r4b = step('receipt', fn () => receipt($acme, '2026-04-08', '300.00'));
check('400.00 paid, then 500.00 credited: a further 100.01 is refused', fn () => refused($apply, ['r' => $r4b, 'i' => $i4, 'a' => '100.01'], 'overpay'));
same('…a partial 60.00 is accepted and leaves 40.00 owed, partially paid', function () use ($apply, $r4b, $i4, $inv) { run($apply, ['r' => $r4b, 'i' => $i4, 'a' => '60.00']); $v = $inv($i4); return [$v['status'], money($v['balance_due'])]; }, ['partially_paid', '40.00']);

echo "== taking the credit off gives the room back\n";
$i5 = step('invoice', fn () => invoice($acme, '2026-05-01', '2026-05-31', '800.00'));
$cn5 = step('credit note', fn () => credit_note($acme, '2026-05-02', '300.00', [[$i5, '300.00']]));
$r5 = step('receipt', fn () => receipt($acme, '2026-05-03', '800.00'));
check('while the credit is applied, 800.00 is refused', fn () => refused($apply, ['r' => $r5, 'i' => $i5, 'a' => '800.00'], 'overpay'));
same('after the credit is unapplied, the full 800.00 is accepted', function () use ($apply, $r5, $i5, $cn5, $inv) {
    run('DELETE FROM credit_applications WHERE credit_note_id = :c AND invoice_id = :i', ['c' => $cn5, 'i' => $i5]);
    run($apply, ['r' => $r5, 'i' => $i5, 'a' => '800.00']); $v = $inv($i5); return [$v['status'], money($v['amount_credited']), money($v['balance_due'])]; }, ['paid', '0.00', '0.00']);

echo "== the guard's other rules still stand\n";
$i6 = step('invoice', fn () => invoice($beta, '2026-06-01', '2026-07-01', '100.00'));
$r6 = step('receipt', fn () => receipt($acme, '2026-06-02', '100.00'));
check('a receipt from another customer is still refused', fn () => refused($apply, ['r' => $r6, 'i' => $i6, 'a' => '50.00'], 'another customer'));
$r7 = step('receipt', fn () => receipt($beta, '2026-06-03', '30.00'));
check('a receipt is still never applied beyond its own amount', fn () => refused($apply, ['r' => $r7, 'i' => $i6, 'a' => '30.01'], 'exceed'));
$i8 = step('invoice', fn () => invoice($beta, '2026-06-05', '2026-07-05', '100.00', 'EUR'));
check('a receipt in another currency is still refused', fn () => refused($apply, ['r' => $r7, 'i' => $i8, 'a' => '10.00'], 'different currencies'));

echo "== the books\n";
same('no invoice anywhere is left with a negative balance due', fn () => (int) one('SELECT count(*) FROM invoices WHERE balance_due < 0'), 0);
same('every invoice shows as paid exactly what its receipts applied, and as credited exactly what its credit notes applied', fn () => (int) one("SELECT count(*) FROM invoices i
    WHERE i.amount_paid <> COALESCE((SELECT sum(amount) FROM receipt_applications WHERE invoice_id = i.id), 0)
       OR i.amount_credited <> COALESCE((SELECT sum(amount) FROM credit_applications WHERE invoice_id = i.id), 0)"), 0);
done_marker();
