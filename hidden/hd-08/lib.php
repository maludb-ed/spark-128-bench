<?php
/** Hidden-test helpers: a self-contained copy of the repo's proof harness (tests/phase2/lib.php + slice1–3), rooted at the candidate tree. */
define('HD_ROOT', getenv('HD_ROOT') ?: '/work');
const BASE = 'http://127.0.0.1:8291';
const JSONH = ['Accept: application/json'];
$GLOBALS['fails'] = 0; $GLOBALS['passes'] = 0;
function need(string $k): string { $v = getenv($k); if ($v === false || $v === '') { fwrite(STDERR, "$k is not set\n"); exit(2); } return $v; }
function ok($c, string $l): void { $c = (bool) $c; $GLOBALS[$c ? 'passes' : 'fails']++; echo ($c ? 'ok   ' : 'FAIL ') . $l . "\n"; }
/** A check whose body may throw: a throw is a failure, never a crash. */
function chk(string $l, callable $fn): void { try { ok($fn(), $l); } catch (Throwable $e) { ok(false, $l . ' [' . get_class($e) . ': ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160) . ']'); } }
function finish(): never { echo "{$GLOBALS['passes']} passed, {$GLOBALS['fails']} failed\n"; exit($GLOBALS['fails'] ? 1 : 0); }
function pdo(): PDO {
    static $p = null;
    return $p ??= new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', need('DB_HOST'), need('DB_PORT'), need('DB_NAME')), need('DB_USER'), need('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}
function q(string $sql, array $args = []): array { $st = pdo()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function one(string $sql, array $args = []) { $st = pdo()->prepare($sql); $st->execute($args); return $st->fetchColumn(); }
function fixture(): array { return json_decode(file_get_contents(__DIR__ . '/dev_directory.json'), true); }
function req(string $method, string $path, array $o = []): array
{
    $ch = curl_init((str_starts_with($path, 'http') ? '' : BASE) . $path);
    $h = $o['headers'] ?? [];
    $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIEJAR => $o['jar'] ?? '/dev/null', CURLOPT_COOKIEFILE => $o['jar'] ?? '/dev/null'];
    if (isset($o['form'])) { $opt[CURLOPT_POSTFIELDS] = http_build_query($o['form']); }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $r = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = substr($r, 0, $hs);
    curl_close($ch);
    return ['code' => $code, 'headers' => $headers, 'body' => substr($r, $hs), 'location' => preg_match('/^Location: (.+)$/mi', $headers, $m) ? trim($m[1]) : ''];
}
function jar(): string { return tempnam(sys_get_temp_dir(), 'hdjar'); }
function csrf_of(string $html): string { preg_match('/name="csrf-token" id="csrf-token-meta" content="([^"]+)"/', $html, $m); return $m[1] ?? ''; }
function handoff(int $member): string
{
    $key = need('ACTION_TOKEN_KEY');
    $payload = $member . '.' . (time() + 60) . '.helpdesk.' . bin2hex(random_bytes(16));
    $token = $payload . '.' . hash_hmac('sha256', 'sso:' . $payload, $key);
    $claims = (fixture()['claims'][(string) $member] ?? []) + ['member_id' => $member];
    $text = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
    return '/sso?' . http_build_query(['token' => $token, 'claims' => $text . '.' . hash_hmac('sha256', $text, $key)]);
}
/** A signed-on cookie jar for a fixture member: 1 owner (admin), 26 Priya (requester), 27 Marco (support, IT), 28 Lena (lead), 29 Colin (collaborator, Facilities), 31 Ext (external). */
function as_member(int $m): string
{
    static $jars = [];
    if (isset($jars[$m])) { return $jars[$m]; }
    $j = jar(); $r = req('GET', handoff($m), ['jar' => $j]);
    if ($r['code'] !== 302) { fwrite(STDERR, "sign-on of $m failed: {$r['code']}\n"); }
    return $jars[$m] = $j;
}
function tok(string $jar): string { static $t = []; return $t[$jar] ??= csrf_of(req('GET', '/', ['jar' => $jar])['body']); }
/** A write as JSON: [status, decoded body, raw response]. */
function act(string $jar, string $path, array $form, array $extraHeaders = []): array
{
    $r = req('POST', $path, ['jar' => $jar, 'headers' => array_merge(JSONH, $extraHeaders), 'form' => $form + ['csrf_token' => tok($jar)]]);
    return [$r['code'], json_decode($r['body'], true) ?? [], $r];
}
/** The same write as a browser form POST: [status, raw response]. */
function act_html(string $jar, string $path, array $form): array { $r = req('POST', $path, ['jar' => $jar, 'form' => $form + ['csrf_token' => tok($jar)]]); return [$r['code'], $r]; }
/** An HTMX POST: [status, body, headers]. */
function hx(string $jar, string $path, array $form, string $target = ''): array
{
    $r = req('POST', $path, ['jar' => $jar, 'form' => $form + ['csrf_token' => tok($jar)], 'headers' => array_values(array_filter(['HX-Request: true', $target !== '' ? 'HX-Target: ' . $target : '']))]);
    return [(int) $r['code'], $r['body'], $r['headers']];
}
function hxget(string $jar, string $path): array { $r = req('GET', $path, ['jar' => $jar, 'headers' => ['HX-Request: true']]); return [(int) $r['code'], $r['body'], $r['headers']]; }
function screen(string $jar, string $path): array { $r = req('GET', $path, ['jar' => $jar, 'headers' => JSONH]); return [$r['code'], json_decode($r['body'], true)['data'] ?? [], $r]; }
function page(string $jar, string $path): array { return req('GET', $path, ['jar' => $jar]); }
function msg(array $body): string { return (string) ($body['error']['message'] ?? ''); }
function mkticket(int $requester, int $queue, string $subject = 'SMOKE ticket', string $category = 'new'): int
{
    $status = (int) one("SELECT id FROM ticket_statuses WHERE category = :c AND archived_at IS NULL ORDER BY is_default DESC, sort_order LIMIT 1", ['c' => $category]);
    return (int) one('INSERT INTO tickets (subject, requester_id, queue_id, status_id, organization_id) VALUES (:s, :r, :q, :st, (SELECT organization_id FROM requesters WHERE id = :r2)) RETURNING id',
        ['s' => $subject, 'r' => $requester, 'q' => $queue, 'st' => $status, 'r2' => $requester]);
}
function requester_of_member(int $m): int { return (int) one('SELECT hd_requester_for_member(:m)', ['m' => $m]); }
function general_queue(): int { return (int) one("SELECT id FROM queues WHERE key = 'general'"); }
function activity(string $action, ?int $since = null): array { return q('SELECT * FROM activity_log WHERE action = :a AND id > :s ORDER BY id', ['a' => $action, 's' => $since ?? 0]); }
function last_activity_id(): int { return (int) one('SELECT COALESCE(max(id), 0) FROM activity_log'); }
function ticket_status(int $id): string { return (string) one('SELECT s.key FROM tickets t JOIN ticket_statuses s ON s.id = t.status_id WHERE t.id = :t', ['t' => $id]); }
/**
 * The world (the repo's slice 3 fixture): queues "SMOKE IT help" (department 5; Marco 27 and Lena 28 hold it, Lena leads) and "SMOKE Facilities" (department 6; Priya 26, Colin 29),
 * a customer company, the external requester Jo, Priya's requester row, and a few tickets: t_jo/t_jo2 (Jo's, IT), t_fac (Jo's, Facilities), t_p1/t_p2 (Priya's, General).
 */
function world(): array
{
    static $W = null;
    if ($W !== null) { return $W; }
    pdo()->exec("SELECT set_config('app.member_id', '1', false)");
    foreach ([1, 26, 27, 28, 29, 31] as $m) { as_member($m); }
    $owner = as_member(1);
    [$c, $b] = act($owner, '/settings/queues/save.php', ['name' => 'SMOKE IT help', 'department' => 5, 'include_department' => 'yes', 'sort_order' => 2]);
    $it = (int) ($b['record_id'] ?? 0);
    [$c, $b] = act($owner, '/settings/queues/save.php', ['name' => 'SMOKE Facilities', 'department' => 6, 'include_department' => 'yes', 'sort_order' => 3]);
    $fac = (int) ($b['record_id'] ?? 0);
    act($owner, '/settings/queues/member.php', ['queue' => $it, 'member' => 28, 'is_lead' => 'yes']);
    $org = (int) one("INSERT INTO organizations (name, support_tier, members_see_each_other) VALUES ('SMOKE Customer Co', 'Gold', true) RETURNING id");
    q("INSERT INTO organization_domains (domain, organization_id) VALUES ('customer.invalid', :o)", ['o' => $org]);
    $jo = (int) one("SELECT hd_requester_for_email('jo@customer.invalid', 'SMOKE Jo')");
    $priya = requester_of_member(26);
    $W = ['it' => $it, 'fac' => $fac, 'org' => $org, 'jo' => $jo, 'priya' => $priya];
    $W['t_jo'] = mkticket($jo, $it, 'SMOKE Printer on fire');
    $W['t_jo2'] = mkticket($jo, $it, 'SMOKE Printer smoking again', 'open');
    $W['t_fac'] = mkticket($jo, $fac, 'SMOKE Chair broken');
    $W['t_p1'] = mkticket($priya, general_queue(), 'SMOKE Priya needs a mouse');
    $W['t_p2'] = mkticket($priya, general_queue(), 'SMOKE Priya needs a desk', 'open');
    return $W;
}
