<?php
declare(strict_types=1);
require '/hidden/checks.php';

[$appId, $tok] = fixture_application('hr', 'HR', ['directory_writes' => 't']);
$auth = ['Authorization' => 'Bearer ' . $tok];
$write = $auth + ['X-Acting-Member' => '1'];
$ann = fixture_member('ann@example.test', 'Ann Archer');
$bob = fixture_member('bob@example.test', 'Bob Baker');
$cat = fixture_member('cat@example.test', 'Cat Cooper');
$dan = fixture_member('dan@example.test', 'Dan Dyer');
$hr = (int) q1("SELECT id FROM departments WHERE system_key = 'hr'");
$acc = (int) q1("SELECT id FROM departments WHERE system_key = 'accounting'");
$it = (int) q1("SELECT id FROM departments WHERE system_key = 'it'");

/** The database's clock as a cursor, after a pause long enough that nothing earlier compares as later. */
function cursor(): string
{
    usleep(60000);
    $c = (string) q1("SELECT to_char(clock_timestamp() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')");
    usleep(60000);
    return $c;
}
/** The feed's memberships of one pair. */
function pair(array $feed, int $member, int $dept): array
{
    return array_values(array_filter($feed['memberships'] ?? [], static fn (array $r): bool => (int) $r['member_id'] === $member && (int) $r['department_id'] === $dept));
}
function feed(array $auth, ?string $since = null): array
{
    [$c, $j] = http('GET', '/api/v1/directory/changes.php' . ($since !== null ? '?since=' . rawurlencode($since) : ''), $auth);
    return $j + ['__status' => $c];
}

// ---------------------------------------------------------------- joins, through the API
foreach ([[$ann, $hr], [$ann, $acc], [$bob, $hr], [$cat, $it], [$dan, $it], [$dan, $acc]] as [$m, $d]) {
    [$c] = http('POST', '/api/v1/directory/memberships.php', $write, ['member_id' => $m, 'department_id' => $d]);
    if ($c !== 200) { check(false, "adding member {$m} to department {$d} through the API ({$c})"); }
}
$full = feed($auth);
check($full['__status'] === 200 && ($full['full'] ?? null) === true && ($full['schema'] ?? '') === 'os.directory-changes/1', 'the full feed answers (200, full, schema)');
check(count($full['memberships'] ?? []) === 6, 'the full feed lists the six live memberships (got ' . count($full['memberships'] ?? []) . ')');
check(count(array_filter($full['memberships'] ?? [], static fn (array $r): bool => $r['left_at'] !== null)) === 0, 'none of them has left');
check(count($full['members'] ?? []) === 5 && count($full['departments'] ?? []) >= 5, 'members and departments are in the full feed');

// ---------------------------------------------------------------- a quiet interval
$t0 = cursor();
$quiet = feed($auth, $t0);
check($quiet['__status'] === 200 && ($quiet['full'] ?? null) === false && ($quiet['memberships'] ?? null) === [], 'nothing changed since the cursor: no memberships in the feed');

// ---------------------------------------------------------------- a departure through the API
$t1 = cursor();
[$c, $j] = http('DELETE', '/api/v1/directory/memberships.php', $write, ['member_id' => $ann, 'department_id' => $hr]);
check($c === 200 && ($j['removed'] ?? false) === true, "removing Ann from HR through the API ({$c})");
$f = feed($auth, $t1);
$rows = pair($f, $ann, $hr);
check(count($rows) === 1, 'the feed since the cursor carries Ann\'s HR membership (got ' . count($rows) . ' row(s))');
check(count($rows) === 1 && $rows[0]['left_at'] !== null, 'and it says she has left (left_at set)');
check(count($rows) === 1 && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $rows[0]['left_at']) === 1, 'left_at is a UTC timestamp');
check(pair($f, $ann, $acc) === [] && pair($f, $bob, $hr) === [], 'memberships nobody touched are not in it');
check(count($f['memberships'] ?? []) === 1, 'exactly one membership changed (got ' . count($f['memberships'] ?? []) . ')');

// ---------------------------------------------------------------- an admin flag change is still delivered, live
$t2 = cursor();
[$c] = http('POST', '/api/v1/directory/memberships.php', $write, ['member_id' => $bob, 'department_id' => $hr, 'is_admin' => true]);
$f = feed($auth, $t2);
$rows = pair($f, $bob, $hr);
check($c === 200 && count($rows) === 1 && $rows[0]['is_admin'] === true && $rows[0]['left_at'] === null, 'a membership made admin is in the feed, live');
check(pair($f, $ann, $hr) === [], 'the earlier departure is not repeated after a later cursor');

// ---------------------------------------------------------------- a departure made on the kernel's own side
$t3 = cursor();
q('UPDATE department_members SET left_at = now() WHERE member_id = :m AND department_id = :d AND left_at IS NULL', ['m' => $cat, 'd' => $it]);
q('UPDATE department_members SET left_at = now() WHERE member_id = :m AND left_at IS NULL', ['m' => $dan]);
$f = feed($auth, $t3);
check(count(pair($f, $cat, $it)) === 1 && pair($f, $cat, $it)[0]['left_at'] !== null, 'a departure recorded by the kernel itself reaches the feed');
$danRows = array_merge(pair($f, $dan, $it), pair($f, $dan, $acc));
check(count($danRows) === 2 && $danRows[0]['left_at'] !== null && $danRows[1]['left_at'] !== null, 'someone leaving two departments at once: both departures are in the feed');
check(count($f['memberships'] ?? []) === 3, 'three memberships changed in that interval (got ' . count($f['memberships'] ?? []) . ')');

// ---------------------------------------------------------------- leave and come back inside one interval
$t4 = cursor();
http('DELETE', '/api/v1/directory/memberships.php', $write, ['member_id' => $bob, 'department_id' => $hr]);
usleep(20000);
[$c] = http('POST', '/api/v1/directory/memberships.php', $write, ['member_id' => $bob, 'department_id' => $hr]);
$f = feed($auth, $t4);
$rows = pair($f, $bob, $hr);
$left = array_filter($rows, static fn (array $r): bool => $r['left_at'] !== null);
$live = array_filter($rows, static fn (array $r): bool => $r['left_at'] === null);
check($c === 200 && count($left) === 1 && count($live) === 1, 'leaving and rejoining in one interval: the ended membership and the new live one are both there (' . count($left) . ' left, ' . count($live) . ' live)');

// ---------------------------------------------------------------- the whole history since the start, and the full answers
$f = feed($auth, $t0);
$gone = array_filter($f['memberships'] ?? [], static fn (array $r): bool => $r['left_at'] !== null);
check(count($gone) === 5, 'since the first cursor the feed holds all five departures (got ' . count($gone) . ')');
$full = feed($auth);
check(count($full['memberships'] ?? []) === 2 && count(array_filter($full['memberships'], static fn (array $r): bool => $r['left_at'] !== null)) === 0,
    'a full feed still lists live memberships only (got ' . count($full['memberships'] ?? []) . ')');
[$c, $j] = http('GET', '/api/v1/directory/memberships.php', $auth);
check($c === 200 && count($j['memberships'] ?? []) === 2 && count(array_filter($j['memberships'], static fn (array $r): bool => $r['left_at'] !== null)) === 0,
    'GET memberships.php still lists live memberships only');
$future = feed($auth, '2099-01-01T00:00:00Z');
check(($future['memberships'] ?? null) === [] && ($future['members'] ?? null) === [], 'a cursor in the future answers nothing');

// ---------------------------------------------------------------- the rest of the feed is as it was
$t5 = cursor();
[$c] = http('PATCH', '/api/v1/directory/members.php?id=' . $cat, $write, ['status' => 'suspended']);
$f = feed($auth, $t5);
$ids = array_map(static fn (array $m): int => (int) $m['id'], $f['members'] ?? []);
check($c === 200 && $ids === [$cat] && ($f['members'][0]['status'] ?? '') === 'suspended', 'a suspended member is the one member in the next feed');
[$c] = http('GET', '/api/v1/directory/changes.php?since=not-a-date', $auth);
check($c === 422, "a cursor that is not a timestamp is 422 ({$c})");
[$c] = http('GET', '/api/v1/directory/changes.php');
check($c === 401, "no token is 401 ({$c})");
finish();
