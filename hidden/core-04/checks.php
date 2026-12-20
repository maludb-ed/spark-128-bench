<?php
declare(strict_types=1);
/** Hidden-test helpers: one line per check, a final "N passed, M failed", exit 0 only when M is 0. */
$GLOBALS['__pass'] = 0; $GLOBALS['__fail'] = 0; $GLOBALS['__done'] = false;
register_shutdown_function(static function (): void {
    if ($GLOBALS['__done']) { return; }
    $e = error_get_last();
    echo 'FAIL the test stopped early' . ($e !== null ? ': ' . substr((string) $e['message'], 0, 300) : '') . "\n";
    echo $GLOBALS['__pass'] . ' passed, ' . ($GLOBALS['__fail'] + 1) . " failed\n";
    exit(1);
});
function check(bool $cond, string $label): bool
{
    $GLOBALS[$cond ? '__pass' : '__fail']++;
    echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
    return $cond;
}
/** Run a block; an exception is one failed check, not the end of the run. */
function attempt(string $label, callable $fn): void
{
    try { $fn(); } catch (Throwable $e) { check(false, $label . ' — threw ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 200)); }
}
function finish(): never
{
    $GLOBALS['__done'] = true;
    echo $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
    exit($GLOBALS['__fail'] === 0 ? 0 : 1);
}
/** [status, decoded json (array), raw body, headers(lowercased name => value)] */
function http(string $method, string $path, array $headers = [], array|string|null $body = null): array
{
    $ch = curl_init(getenv('BENCH_URL') . $path);
    $h = ['Accept: application/json'];
    foreach ($headers as $k => $v) { $h[] = $k . ': ' . $v; }
    if (is_array($body)) { $body = json_encode($body); $h[] = 'Content-Type: application/json'; }
    $respHeaders = [];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $h,
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
            if (str_contains($line, ':')) { [$n, $v] = explode(':', $line, 2); $respHeaders[strtolower(trim($n))] = trim($v); }
            return strlen($line);
        }]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode($raw, true);
    return [$code, is_array($j) ? $j : [], $raw, $respHeaders];
}
/** A superuser connection for fixtures and for reading what the code under test wrote. */
function su(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=' . getenv('DB_NAME'), 'bench_su', 'benchpw',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec("SET TIME ZONE 'UTC'");
    }
    return $pdo;
}
function q(string $sql, array $args = []): array { $st = su()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function q1(string $sql, array $args = []): mixed { $st = su()->prepare($sql); $st->execute($args); $v = $st->fetchColumn(); return $v === false ? null : $v; }
/** An active application with a fresh application token: [id, raw token]. */
function fixture_application(string $key, string $name, array $extra = []): array
{
    $cols = $extra + ['name' => $name, 'app_key' => $key, 'category' => 'other', 'description' => 'bench', 'is_self_hosted' => 't',
        'url' => "http://{$key}.invalid", 'criticality' => 'low', 'status' => 'active', 'scope_kind' => 'none', 'sso_path' => '/sso', 'created_by' => 1];
    $id = (int) q1('INSERT INTO applications (' . implode(', ', array_keys($cols)) . ') VALUES (:' . implode(', :', array_keys($cols)) . ') RETURNING id', $cols);
    $raw = 'osapp_' . bin2hex(random_bytes(24));
    q("INSERT INTO mcp_access_tokens (member_id, label, token_hash, scope, application_id) VALUES (1, :l, :h, 'application', :a)",
        ['l' => "bench {$key}", 'h' => hash('sha256', $raw), 'a' => $id]);
    return [$id, $raw];
}
/** A member; returns the id. */
function fixture_member(string $email, string $name, array $extra = []): int
{
    $cols = $extra + ['email' => $email, 'password_hash' => 'x', 'display_name' => $name, 'role' => 'member', 'business_role' => 'user', 'status' => 'active'];
    return (int) q1('INSERT INTO members (' . implode(', ', array_keys($cols)) . ', email_verified_at) VALUES (:' . implode(', :', array_keys($cols)) . ', now()) RETURNING id', $cols);
}
