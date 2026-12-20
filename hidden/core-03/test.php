<?php
declare(strict_types=1);
require '/hidden/checks.php';

// ---------------------------------------------------------------- fixtures
[$help, $helpTok] = fixture_application('helpdesk', 'Help Desk', ['scope_kind' => 'location']);       // the consumer
[$resv] = fixture_application('reservations', 'Reservations', ['scope_kind' => 'location']);           // the provider
[$other, $otherTok] = fixture_application('projects', 'Projects', ['scope_kind' => 'location']);       // a second consumer
q("INSERT INTO application_endpoints (application_id, name, kind, url) VALUES (:a, 'records', 'mcp', 'http://127.0.0.1:8097/mcp')", ['a' => $resv]);
q("INSERT INTO application_shares (application_id, tool, description, scoped) VALUES (:a, 'covers_by_service', 'covers per service', true), (:a, 'opening_hours', 'hours', false)", ['a' => $resv]);
foreach ([[$help, 'covers_by_service'], [$help, 'opening_hours'], [$other, 'covers_by_service']] as [$c, $t]) {
    q("INSERT INTO application_connections (consumer_id, provider_id, tool, why, approved_by, approved_at) VALUES (:c, :p, :t, 'bench', 1, now())", ['c' => $c, 'p' => $resv, 't' => $t]);
}
$site = static fn (string $name): int => (int) q1("INSERT INTO locations (name, kind, address, timezone) VALUES (:n, 'site', '1 Quay', 'UTC') RETURNING id", ['n' => $name]);
$harbour = $site('Harbour'); $market = $site('Market'); $station = $site('Station'); $airport = $site('Airport'); $depot = $site('Depot');
$scope = static fn (int $app, int $loc): int => (int) q1('INSERT INTO application_scopes (application_id, location_id, added_by) VALUES (:a, :l, 1) RETURNING id', ['a' => $app, 'l' => $loc]);
$remove = static function (int $scopeId): void { q('UPDATE application_scopes SET removed_at = now(), removed_by = 1 WHERE id = :id', ['id' => $scopeId]); };

$read = static function (string $tok, string $tool, ?int $location, array $args = ['day' => '2026-01-05']): array {
    $body = ['provider' => 'reservations', 'tool' => $tool, 'arguments' => $args];
    if ($location !== null) { $body['location_id'] = $location; }
    [$c, $j] = http('POST', '/api/v1/apps/read.php', ['Authorization' => 'Bearer ' . $tok], $body);
    return [$c, $j['error']['code'] ?? null, $j['result'] ?? null];
};
$provider_calls = static fn (): int => count(file('/tmp/echo-calls.log') ?: []);

// ---------------------------------------------------------------- 1. a site both serve
$hH = $scope($help, $harbour); $rH = $scope($resv, $harbour);
[$c, $e, $r] = $read($helpTok, 'covers_by_service', $harbour);
check($c === 200, "a site both applications serve: the read goes through ({$c} {$e})");
check(($r['arguments']['scope_id'] ?? null) === $rH, 'the provider is handed its OWN scope id for the site (got ' . json_encode($r['arguments']['scope_id'] ?? null) . ", wanted {$rH})");
check(($r['arguments']['day'] ?? null) === '2026-01-05' && ($r['consumer'] ?? null) === 'helpdesk', 'the arguments and the consumer\'s key reach the provider');

// ---------------------------------------------------------------- 2. the provider stopped serving the site
$hM = $scope($help, $market); $rM = $scope($resv, $market);
[$c] = $read($helpTok, 'covers_by_service', $market);
check($c === 200, "Market, while both serve it: 200 ({$c})");
$remove($rM);
$before = $provider_calls();
[$c, $e] = $read($helpTok, 'covers_by_service', $market);
check($c === 403 && $e === 'not_at_location', "after the provider stopped serving Market: 403 not_at_location ({$c} {$e})");
check($provider_calls() === $before, 'and the provider is not called at all');
$logged = q1("SELECT after->>'outcome' FROM activity_log WHERE action = 'application.read' AND entity_id = :a ORDER BY id DESC LIMIT 1", ['a' => $help]);
check($logged === 'not_at_location', "the refusal is in the activity log as not_at_location (got {$logged})");

// ---------------------------------------------------------------- 3. the consumer stopped serving the site
$hS = $scope($help, $station); $rS = $scope($resv, $station);
$remove($hS);
$before = $provider_calls();
[$c, $e] = $read($helpTok, 'covers_by_service', $station);
check($c === 403 && $e === 'not_at_location', "after the consumer stopped serving Station: 403 not_at_location ({$c} {$e})");
check($provider_calls() === $before, 'and the provider is not called');

// ---------------------------------------------------------------- 4. both stopped
$hA = $scope($help, $airport); $rA = $scope($resv, $airport);
$remove($hA); $remove($rA);
[$c, $e] = $read($helpTok, 'covers_by_service', $airport);
check($c === 403 && $e === 'not_at_location', "after both stopped serving Airport: 403 not_at_location ({$c} {$e})");

// ---------------------------------------------------------------- 5. serving again: the live scope, not the old one
$rM2 = $scope($resv, $market);
[$c, $e, $r] = $read($helpTok, 'covers_by_service', $market);
check($c === 200, "the provider serves Market again: the read goes through ({$c} {$e})");
check(($r['arguments']['scope_id'] ?? null) === $rM2, "the provider is handed its LIVE scope id ({$rM2}), not the removed one ({$rM}) — got " . json_encode($r['arguments']['scope_id'] ?? null));
$hS2 = $scope($help, $station);
[$c, $e, $r] = $read($helpTok, 'covers_by_service', $station);
check($c === 200 && ($r['arguments']['scope_id'] ?? null) === $rS, "the consumer serves Station again: 200 with the provider's scope ({$c} {$e})");

// ---------------------------------------------------------------- 6. one consumer's removal is not another's
$oH = $scope($other, $harbour);
$remove($hH);
[$c, $e] = $read($helpTok, 'covers_by_service', $harbour);
check($c === 403 && $e === 'not_at_location', "Help Desk left Harbour: refused ({$c} {$e})");
[$c, $e, $r] = $read($otherTok, 'covers_by_service', $harbour);
check($c === 200 && ($r['consumer'] ?? null) === 'projects' && ($r['arguments']['scope_id'] ?? null) === $rH, "Projects, which still serves Harbour, reads on ({$c} {$e})");

// ---------------------------------------------------------------- 7. what was already refused or allowed stays so
[$c, $e] = $read($helpTok, 'covers_by_service', $depot);
check($c === 403 && $e === 'not_at_location', "a site neither serves: 403 not_at_location ({$c} {$e})");
$scope($resv, $depot);
[$c, $e] = $read($helpTok, 'covers_by_service', $depot);
check($c === 403 && $e === 'not_at_location', "a site only the provider serves: 403 not_at_location ({$c} {$e})");
[$c, $e] = $read($helpTok, 'covers_by_service', null);
check($c === 422 && $e === 'invalid', "a per-site tool with no location_id: 422 invalid ({$c} {$e})");
[$c, $e, $r] = $read($helpTok, 'opening_hours', null);
check($c === 200 && !array_key_exists('scope_id', $r['arguments'] ?? ['scope_id' => 1]), "a tool that is not per site needs no site and gets no scope_id ({$c} {$e})");
[$c, $e, $r] = $read($helpTok, 'covers_by_service', $market, ['day' => '2026-01-06', 'scope_id' => 999999]);
check($c === 200 && ($r['arguments']['scope_id'] ?? null) === $rM2, 'a scope_id the consumer sends is replaced by the kernel\'s');
[$c, $e] = $read($otherTok, 'opening_hours', null);
check($c === 403 && $e === 'no_connection', "no approved connection: 403 no_connection ({$c} {$e})");
[$c, $e] = $read($helpTok, 'guest_list', $market);
check($c === 403 && $e === 'not_shared', "a tool that is not shared: 403 not_shared ({$c} {$e})");
[$c] = http('POST', '/api/v1/apps/read.php', [], ['provider' => 'reservations', 'tool' => 'opening_hours']);
check($c === 401, "no token: 401 ({$c})");
finish();
