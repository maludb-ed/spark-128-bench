<?php
/**
 * Hidden-test kit: checks print "ok   label" / "FAIL label"; a script ends with done_marker(). The database is reached as the application's
 * writer role (gl_rw) with app.member_id set, exactly as PHP reaches it; the application (when a test needs it) is on :8391.
 * The cast (ids the directory fixture uses): 1 owner (super-admin), 26 Vera (viewer), 27 Bea (bookkeeper), 28 Carl (controller), 29 Ann (accountant).
 */
declare(strict_types=1);
error_reporting(E_ALL);
const BASE = 'http://127.0.0.1:8391';
const JSONH = ['Accept: application/json'];
define('WORK', getenv('GL_WORK') ?: '/work');
function need(string $k): string { $v = getenv($k); if ($v === false || $v === '') { fwrite(STDERR, "$k is not set\n"); exit(2); } return $v; }
function ok(bool $c, string $l): void { echo ($c ? 'ok   ' : 'FAIL ') . $l . "\n"; }
/** A check whose body may throw: an exception is a failure that says why. */
function check(string $l, callable $fn): void
{
    try { $r = $fn(); ok($r === true, $l . ($r === true ? '' : ' (got: ' . (is_scalar($r) || $r === null ? var_export($r, true) : json_encode($r)) . ')')); }
    catch (Throwable $e) { ok(false, $l . ' (threw: ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 220) . ')'); }
}
/** Equality with the two values shown on failure. */
function same(string $l, callable $fn, mixed $want): void
{
    try { $got = $fn(); ok($got === $want, $l . ($got === $want ? '' : ' (got: ' . json_encode($got) . ', wanted: ' . json_encode($want) . ')')); }
    catch (Throwable $e) { ok(false, $l . ' (threw: ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 220) . ')'); }
}
/** A fixture step: a failure is reported once and the script goes on. */
function step(string $l, callable $fn): mixed
{
    try { return $fn(); } catch (Throwable $e) { ok(false, 'fixture: ' . $l . ' (threw: ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 220) . ')'); return null; }
}
function done_marker(): never { echo 'DONE ' . basename($_SERVER['SCRIPT_FILENAME']) . "\n"; exit(0); }
function pdo(): PDO
{
    static $p = null;
    if ($p === null) {
        $p = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', need('DB_HOST'), need('DB_PORT'), need('DB_NAME')), need('DB_USER'), need('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $p->exec("SET TIME ZONE 'UTC'");
    }
    return $p;
}
function q(string $sql, array $args = []): array { $st = pdo()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function one(string $sql, array $args = []): mixed { $st = pdo()->prepare($sql); $st->execute($args); return $st->fetchColumn(); }
function run(string $sql, array $args = []): void { pdo()->prepare($sql)->execute($args); }
/** Act as a member on the test's own connection (what db_apply_context() does for a request). '' = nobody. */
function acting(int|string $member): void { one("SELECT set_config('app.member_id', :m, false)", ['m' => (string) $member]); }
/** Money as the database prints it, normalised to two decimals ("-0.50"); null stays null. */
function money(mixed $v): ?string { return $v === null || $v === false ? null : number_format((float) $v, 2, '.', ''); }
/** True when the statement is refused with a message containing $like (case-blind). */
function refused(string $sql, array $args, string $like): bool|string
{
    pdo()->beginTransaction();
    try { $st = pdo()->prepare($sql); $st->execute($args); $st->fetchAll(); pdo()->rollBack(); return 'was not refused'; }
    catch (Throwable $e) { if (pdo()->inTransaction()) { pdo()->rollBack(); } return stripos($e->getMessage(), $like) !== false ? true : 'refused, but said: ' . substr($e->getMessage(), 0, 200); }
}

// ---- fixtures ------------------------------------------------------------------------------------------------------------------
function seed_cast(): void
{
    pdo()->exec("INSERT INTO members (id, member_kind, display_name, email, business_role, status, capability, roles) VALUES
        (1,  'human', 'SMOKE Owner', 'owner@example.invalid', 'super_admin', 'active', 'admin', '{admin}'),
        (26, 'human', 'SMOKE Vera',  'vera@example.invalid',  'user', 'active', 'read',  '{user}'),
        (27, 'human', 'SMOKE Bea',   'bea@example.invalid',   'user', 'active', 'write', '{bookkeeper,user}'),
        (28, 'human', 'SMOKE Carl',  'carl@example.invalid',  'user', 'active', 'write', '{controller,user}'),
        (29, 'human', 'SMOKE Ann',   'ann@cpa.invalid',       'user', 'active', 'write', '{accountant,user}')
        ON CONFLICT (id) DO NOTHING");
    pdo()->exec("INSERT INTO departments (id, name, is_system, system_key) VALUES (3, 'Accounting', true, 'accounting'), (5, 'IT', true, 'it'), (6, 'Front Office', true, 'front_office') ON CONFLICT (id) DO NOTHING");
}
function fiscal_year(string $start): int { return (int) one('SELECT gl_fiscal_year_create(:s::date)', ['s' => $start]); }
function account_id(string $code): int { return (int) one('SELECT id FROM accounts WHERE code = :c', ['c' => $code]); }
function period_id(string $name): int { return (int) one('SELECT id FROM fiscal_periods WHERE name = :n', ['n' => $name]); }
function add_account(string $code, string $name, string $type, string $subtype = 'other', ?string $parentCode = null): int
{
    return (int) one('INSERT INTO accounts (code, name, account_type, subtype, parent_id) VALUES (:c, :n, :t, :s, :p) RETURNING id',
        ['c' => $code, 'n' => $name, 't' => $type, 's' => $subtype, 'p' => $parentCode === null ? null : account_id($parentCode)]);
}
/** A journal entry by SQL: $lines = [[code, debit, credit, ['department_id' =>, 'site_id' =>, 'customer_id' =>, 'vendor_id' =>]?], …]. Posted unless $post is false. Answers its id. */
function entry(string $date, array $lines, string $memo = 'SMOKE entry', bool $post = true, int $by = 1): int
{
    pdo()->beginTransaction();
    try {
        $id = (int) one('INSERT INTO journal_entries (entry_date, memo, created_by) VALUES (:d, :m, :by) RETURNING id', ['d' => $date, 'm' => $memo, 'by' => $by]);
        $n = 0;
        foreach ($lines as $l) {
            $n++;
            $o = $l[3] ?? [];
            run('INSERT INTO journal_lines (entry_id, line_no, account_id, debit, credit, department_id, site_id, customer_id, vendor_id) VALUES (:e, :n, :a, :d, :c, :dep, :site, :cu, :ve)',
                ['e' => $id, 'n' => $n, 'a' => account_id($l[0]), 'd' => $l[1], 'c' => $l[2], 'dep' => $o['department_id'] ?? null, 'site' => $o['site_id'] ?? null, 'cu' => $o['customer_id'] ?? null, 've' => $o['vendor_id'] ?? null]);
        }
        if ($post) { one('SELECT (gl_entry_post(:e, :by)).id', ['e' => $id, 'by' => $by]); }
        pdo()->commit();
        return $id;
    } catch (Throwable $e) { if (pdo()->inTransaction()) { pdo()->rollBack(); } throw $e; }
}
/** An account's balance in its normal sense as the database answers it (as the owner). */
function balance(string $code, string $asOf): string { return money(one('SELECT gl_account_balance(:a, :d::date)', ['a' => account_id($code), 'd' => $asOf])); }
/** Debits minus credits of an account straight from the posted lines (independent of every gl_* statement function). */
function raw_net(string $code, string $asOf, ?string $from = null): string
{
    return money(one("SELECT COALESCE(sum(l.debit - l.credit), 0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.status IN ('posted', 'reversed')
                       WHERE l.account_id = :a AND e.entry_date <= :d::date AND (:f::date IS NULL OR e.entry_date >= :f::date)", ['a' => account_id($code), 'd' => $asOf, 'f' => $from]));
}
function customer(string $name, array $o = []): int
{
    return (int) one('INSERT INTO customers (name, email, terms_days, currency, created_by) VALUES (:n, :e, :t, :c, 27) RETURNING id', ['n' => $name, 'e' => $o['email'] ?? null, 't' => $o['terms_days'] ?? 30, 'c' => $o['currency'] ?? null]);
}
function vendor(string $name): int { return (int) one('INSERT INTO vendors (name, terms_days, created_by) VALUES (:n, 30, 27) RETURNING id', ['n' => $name]); }
/** A draft invoice with lines [[description, qty, unit_price, income code, tax_rate_id?], …]; answers its id. */
function invoice_draft(int $customer, string $issue, string $due, array $lines, string $currency = 'USD'): int
{
    $id = (int) one('INSERT INTO invoices (customer_id, issue_date, due_date, currency, created_by) VALUES (:c, :i, :d, :cur, 27) RETURNING id', ['c' => $customer, 'i' => $issue, 'd' => $due, 'cur' => $currency]);
    foreach ($lines as $n => $l) {
        run('INSERT INTO invoice_lines (invoice_id, sort_order, description, quantity, unit_price, tax_rate_id, income_account_id) VALUES (:i, :n, :d, :q, :p, :t, :a)',
            ['i' => $id, 'n' => $n + 1, 'd' => $l[0], 'q' => $l[1], 'p' => $l[2], 't' => $l[4] ?? null, 'a' => account_id($l[3] ?? '4100')]);
    }
    return $id;
}
function invoice_issue(int $id, int $by = 27): void { one('SELECT (gl_invoice_issue(:i, :by)).id', ['i' => $id, 'by' => $by]); }
function invoice(int $customer, string $issue, string $due, string $amount, string $currency = 'USD'): int
{
    $id = invoice_draft($customer, $issue, $due, [['SMOKE work', 1, $amount, '4100']], $currency);
    invoice_issue($id);
    return $id;
}
/** A recorded (posted) receipt, optionally applied to invoices [[invoice id, amount], …]; answers its id. */
function receipt(int $customer, string $date, string $amount, array $apply = [], string $currency = 'USD'): int
{
    $id = (int) one("INSERT INTO receipts (customer_id, received_on, amount, currency, method, recorded_by) VALUES (:c, :d, :a, :cur, 'transfer', 27) RETURNING id", ['c' => $customer, 'd' => $date, 'a' => $amount, 'cur' => $currency]);
    one('SELECT (gl_receipt_post(:r, 27)).id', ['r' => $id]);
    foreach ($apply as [$inv, $amt]) { run('INSERT INTO receipt_applications (receipt_id, invoice_id, amount, applied_by) VALUES (:r, :i, :a, 27)', ['r' => $id, 'i' => $inv, 'a' => $amt]); }
    return $id;
}
/** An issued credit note, optionally applied; answers its id. */
function credit_note(int $customer, string $date, string $amount, array $apply = [], string $currency = 'USD'): int
{
    $id = (int) one("INSERT INTO credit_notes (customer_id, issue_date, currency, reason, created_by) VALUES (:c, :d, :cur, 'SMOKE credit', 27) RETURNING id", ['c' => $customer, 'd' => $date, 'cur' => $currency]);
    run("INSERT INTO credit_note_lines (credit_note_id, sort_order, description, quantity, unit_price, income_account_id) VALUES (:n, 1, 'SMOKE credit', 1, :a, :acc)", ['n' => $id, 'a' => $amount, 'acc' => account_id('4100')]);
    one('SELECT (gl_credit_note_issue(:n, 27)).id', ['n' => $id]);
    foreach ($apply as [$inv, $amt]) { run('INSERT INTO credit_applications (credit_note_id, invoice_id, amount, applied_by) VALUES (:n, :i, :a, 27)', ['n' => $id, 'i' => $inv, 'a' => $amt]); }
    return $id;
}

// ---- the application over HTTP ---------------------------------------------------------------------------------------------------
/** One request. $o: jar, headers[], form[]. Returns code, headers, body, location. */
function req(string $method, string $path, array $o = []): array
{
    $ch = curl_init((str_starts_with($path, 'http') ? '' : BASE) . $path);
    $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIEJAR => $o['jar'] ?? '/dev/null', CURLOPT_COOKIEFILE => $o['jar'] ?? '/dev/null', CURLOPT_HTTPHEADER => $o['headers'] ?? []];
    if (isset($o['form'])) { $opt[CURLOPT_POSTFIELDS] = http_build_query($o['form']); }
    curl_setopt_array($ch, $opt);
    $r = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = substr($r, 0, $hs);
    return ['code' => $code, 'headers' => $headers, 'body' => substr($r, $hs), 'location' => preg_match('/^Location: (.+)$/mi', $headers, $m) ? trim($m[1]) : ''];
}
function csrf_of(string $html): string { preg_match('/name="csrf-token" id="csrf-token-meta" content="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
/** A signed-on cookie jar for a member of the cast (the kernel's hand-off, signed with the scratch key). */
function as_member(int $member): string
{
    static $jars = [];
    if (isset($jars[$member])) { return $jars[$member]; }
    $key = need('ACTION_TOKEN_KEY');
    $fixture = json_decode((string) file_get_contents(__DIR__ . '/dev_directory.json'), true);
    $payload = $member . '.' . (time() + 60) . '.gl.' . bin2hex(random_bytes(16));
    $token = $payload . '.' . hash_hmac('sha256', 'sso:' . $payload, $key);
    $claims = ($fixture['claims'][(string) $member] ?? []) + ['member_id' => $member];
    $text = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
    $jar = tempnam(sys_get_temp_dir(), 'gljar');
    $r = req('GET', '/sso?' . http_build_query(['token' => $token, 'claims' => $text . '.' . hash_hmac('sha256', $text, $key)]), ['jar' => $jar]);
    if ($r['code'] !== 302) { throw new RuntimeException("sign-on of member $member answered {$r['code']}"); }
    return $jars[$member] = $jar;
}
/** A write as a signed-on person, answered as JSON: [status, decoded body]. A sign-on that fails answers [0, []]. */
function act(int $member, string $path, array $form): array
{
    static $tok = [];
    try {
        $jar = as_member($member);
        $tok[$member] ??= csrf_of(req('GET', '/', ['jar' => $jar])['body']);
        $r = req('POST', $path, ['jar' => $jar, 'headers' => JSONH, 'form' => $form + ['csrf_token' => $tok[$member]]]);
        return [$r['code'], json_decode($r['body'], true) ?? []];
    } catch (Throwable $e) { return [0, ['error' => ['message' => $e->getMessage()]]]; }
}
/** A screen as JSON: [status, data]. */
function screen(int $member, string $path): array
{
    try { $r = req('GET', $path, ['jar' => as_member($member), 'headers' => JSONH]); return [$r['code'], json_decode($r['body'], true)['data'] ?? []]; }
    catch (Throwable $e) { return [0, []]; }
}
/** A page (or a fragment, with HTMX headers) as HTML: [status, body]. */
function html(int $member, string $path, array $headers = []): array
{
    try { $r = req('GET', $path, ['jar' => as_member($member), 'headers' => $headers]); return [$r['code'], $r['body']]; }
    catch (Throwable $e) { return [0, '']; }
}
function err_message(array $body): string { return (string) ($body['error']['message'] ?? ''); }
function err_fields(array $body): array { return (array) ($body['error']['fields'] ?? []); }
