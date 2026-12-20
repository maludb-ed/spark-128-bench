<?php
declare(strict_types=1);
require '/hidden/checks.php';

[$appId, $tok] = fixture_application('hr', 'HR', ['directory_writes' => 't']);
$auth = ['Authorization' => 'Bearer ' . $tok];
$hr = (int) q1("SELECT id FROM departments WHERE system_key = 'hr'");
$acc = (int) q1("SELECT id FROM departments WHERE system_key = 'accounting'");
$it = (int) q1("SELECT id FROM departments WHERE system_key = 'it'");

// member 1 is the owner (Olive Owner, owner@example.test, super_admin). Twelve more:
$m = [];
$m['ann'] = fixture_member('ann.archer@example.test', 'Ann Archer', ['job_title' => 'Recruiter']);
$m['bob'] = fixture_member('bob@example.test', 'Bob Baker', ['status' => 'suspended']);
$m['cat'] = fixture_member('cat@example.test', 'Cat Cooper', ['business_role' => 'dept_admin']);
$m['dan'] = fixture_member('dan@example.test', 'Dan Dyer', ['status' => 'offboarded']);
$m['bot1'] = fixture_member('ledger-bot@agents.example.test', 'Ledger Bot', ['member_kind' => 'agent']);
$m['eve'] = fixture_member('eve@example.test', 'Eve_Ember');
$m['fay'] = fixture_member('fay@example.test', 'Fay 100% Fisher');
$m['gus'] = fixture_member('gus@archer-mail.test', 'Gus Grant', ['is_external' => 't']);
$m['bot2'] = fixture_member('audit-bot@agents.example.test', 'Audit Bot', ['member_kind' => 'agent', 'status' => 'suspended']);
$m['hal'] = fixture_member('hal@example.test', 'Hal Hart');
$m['ivy'] = fixture_member('ivy@example.test', 'Ivy ARCHER-Jones');
$m['jon'] = fixture_member('jon@example.test', 'Jon Jay', ['status' => 'suspended']);
$join = static function (int $member, int $dept, bool $primary = false, ?string $left = null): void {
    q('INSERT INTO department_members (department_id, member_id, is_primary, left_at) VALUES (:d, :m, :p, :l)', ['d' => $dept, 'm' => $member, 'p' => $primary ? 't' : 'f', 'l' => $left]);
};
$join($m['ann'], $hr, true); $join($m['ann'], $acc);
$join($m['bob'], $hr);
$join($m['cat'], $it, true);
$join($m['bot1'], $acc);
$join($m['hal'], $hr, false, '2026-01-01 00:00:00+00');          // left HR
$join($m['hal'], $it);
$join($m['jon'], $acc);
$all = array_merge([1], array_values($m));                        // ascending ids

$get = static function (string $query) use ($auth): array {
    [$c, $j] = http('GET', '/api/v1/directory/members.php' . ($query !== '' ? '?' . $query : ''), $auth);
    return [$c, $j, $j['error']['code'] ?? null];
};
$ids = static fn (array $j): array => array_map(static fn (array $r): int => (int) $r['id'], $j['members'] ?? []);

// ---------------------------------------------------------------- the plain list is what it was
[$c, $plain] = $get('');
check($c === 200 && ($plain['schema'] ?? '') === 'os.directory/1' && $ids($plain) === $all, "no parameters: every member, in id order ({$c}, " . count($plain['members'] ?? []) . ' members)');
$annRow = array_values(array_filter($plain['members'] ?? [], static fn (array $r): bool => (int) $r['id'] === $m['ann']))[0] ?? [];
check(array_keys($annRow) === ['id', 'display_name', 'email', 'member_kind', 'business_role', 'is_external', 'status', 'job_title', 'phone', 'timezone', 'departments', 'updated_at'],
    'a member row keeps its twelve fields, in order');
check(array_column($annRow['departments'] ?? [], 'name') === ['HR', 'Accounting'], 'with live departments, primary first');
check(!array_key_exists('next_after', $plain), 'no next_after when no limit was asked for');

// ---------------------------------------------------------------- filters
[$c, $j] = $get('status=suspended');
check($c === 200 && $ids($j) === [$m['bob'], $m['bot2'], $m['jon']], "status=suspended ({$c}: " . implode(',', $ids($j)) . ')');
[$c, $j] = $get('status=offboarded');
check($c === 200 && $ids($j) === [$m['dan']], 'status=offboarded');
[$c, $j] = $get('kind=agent');
check($c === 200 && $ids($j) === [$m['bot1'], $m['bot2']], 'kind=agent');
[$c, $j] = $get('kind=human&status=active');
check($c === 200 && $ids($j) === [1, $m['ann'], $m['cat'], $m['eve'], $m['fay'], $m['gus'], $m['hal'], $m['ivy']], 'kind=human&status=active: both must hold');
[$c, $j] = $get('department_id=' . $hr);
check($c === 200 && $ids($j) === [$m['ann'], $m['bob']], "department_id: members with a LIVE membership there — someone who left is not listed ({$c}: " . implode(',', $ids($j)) . ')');
$r = array_values(array_filter($j['members'] ?? [], static fn (array $x): bool => (int) $x['id'] === $m['ann']))[0] ?? [];
check(count($r['departments'] ?? []) === 2, 'a member found through one department still lists all their live departments');
[$c, $j] = $get('department_id=' . $acc . '&kind=agent');
check($c === 200 && $ids($j) === [$m['bot1']], 'department_id with kind');
[$c, $j] = $get('department_id=999999');
check($c === 200 && ($j['members'] ?? null) === [], "a department nobody is in (or that does not exist): 200 and an empty list ({$c})");

// ---------------------------------------------------------------- q
[$c, $j] = $get('q=archer');
check($c === 200 && $ids($j) === [$m['ann'], $m['gus'], $m['ivy']], "q matches the name or the email, case-insensitively ({$c}: " . implode(',', $ids($j)) . ')');
[$c, $j] = $get('q=' . rawurlencode('  ARCHER '));
check($c === 200 && $ids($j) === [$m['ann'], $m['gus'], $m['ivy']], 'q is trimmed');
[$c, $j] = $get('q=_');
check($c === 200 && $ids($j) === [$m['eve']], "q=_ is a literal underscore, not a wildcard ({$c}: " . implode(',', $ids($j)) . ')');
[$c, $j] = $get('q=' . rawurlencode('%'));
check($c === 200 && $ids($j) === [$m['fay']], "q=% is a literal percent sign ({$c}: " . implode(',', $ids($j)) . ')');
[$c, $j] = $get('q=' . rawurlencode('agents.example') . '&status=active');
check($c === 200 && $ids($j) === [$m['bot1']], 'q with status');
[$c, $j] = $get('q=' . rawurlencode("o'brien"));
check($c === 200 && ($j['members'] ?? null) === [], "q with a quote in it is just a string ({$c})");
[$c, $j] = $get('q=zzzz');
check($c === 200 && ($j['members'] ?? null) === [], 'q matching nobody: an empty list');

// ---------------------------------------------------------------- paging
[$c, $j] = $get('limit=5');
check($c === 200 && $ids($j) === array_slice($all, 0, 5) && ($j['next_after'] ?? null) === $all[4], "limit=5: the first five and next_after = the fifth id ({$c})");
$seen = []; $after = 0; $pages = 0; $ok = true;
do {
    [$c, $j] = $get('limit=5&after=' . $after);
    $ok = $ok && $c === 200 && array_key_exists('next_after', $j);
    $seen = array_merge($seen, $j['members'] ?? []);
    $after = $j['next_after'] ?? null;
    $pages++;
} while ($after !== null && $pages < 10);
check($ok && $pages === 3, "walking with limit=5 takes three pages for thirteen members (took {$pages})");
check($seen === ($plain['members'] ?? null), 'the pages put together are exactly the plain list');
[$c, $j] = $get('limit=13');
check($c === 200 && count($j['members'] ?? []) === 13 && array_key_exists('next_after', $j) && $j['next_after'] === null, 'limit equal to what there is: one page, next_after null');
[$c, $j] = $get('limit=12');
check($c === 200 && count($j['members'] ?? []) === 12 && ($j['next_after'] ?? null) === $all[11], 'limit one short: next_after points on');
[$c, $j] = $get('limit=12&after=' . $all[11]);
check($c === 200 && $ids($j) === [$all[12]] && $j['next_after'] === null, 'and the last page holds the one that was left');
[$c, $j] = $get('limit=500&after=' . $all[12]);
check($c === 200 && ($j['members'] ?? null) === [] && array_key_exists('next_after', $j) && $j['next_after'] === null, 'after the last id: an empty page, next_after null');
[$c, $j] = $get('after=' . $all[9]);
check($c === 200 && $ids($j) === array_slice($all, 10) && !array_key_exists('next_after', $j), 'after without limit: everything above that id, no next_after');
[$c, $j] = $get('status=suspended&limit=2');
check($c === 200 && $ids($j) === [$m['bob'], $m['bot2']] && ($j['next_after'] ?? null) === $m['bot2'], 'paging inside a filter: next_after is the last id of the page');
[$c, $j] = $get('status=suspended&limit=2&after=' . $m['bot2']);
check($c === 200 && $ids($j) === [$m['jon']] && $j['next_after'] === null, 'and the filter holds on the next page');
[$c, $j] = $get('q=archer&limit=1&after=' . $m['ann']);
check($c === 200 && $ids($j) === [$m['gus']] && ($j['next_after'] ?? null) === $m['gus'], 'q, limit and after together');

// ---------------------------------------------------------------- what is not understood is refused
foreach (['limit=0', 'limit=501', 'limit=abc', 'limit=-1', 'limit=2.5', 'limit=', 'after=-1', 'after=x', 'status=retired', 'status=', 'kind=robot', 'department_id=0', 'department_id=hr', 'q=', 'q=' . str_repeat('a', 101), 'q=' . rawurlencode('   ')] as $bad) {
    [$c, , $e] = $get($bad);
    check($c === 422 && $e === 'invalid', "?{$bad}: 422 invalid ({$c} {$e})");
}
[$c, $j] = $get('limit=500&after=0');
check($c === 200 && count($j['members'] ?? []) === 13, 'limit=500 and after=0 are the edges that are allowed');

// ---------------------------------------------------------------- one member
[$c, $j] = $get('id=' . $m['ann']);
check($c === 200 && ($j['schema'] ?? '') === 'os.directory/1' && ($j['member'] ?? null) === $annRow, "?id= answers that one member, the same row as in the list ({$c})");
[$c, $j] = $get('id=' . $m['hal']);
check($c === 200 && array_column($j['member']['departments'] ?? [], 'name') === ['IT'], 'with live departments only');
[$c, $j] = $get('id=' . $m['dan']);
check($c === 200 && ($j['member']['status'] ?? '') === 'offboarded', 'an offboarded member can still be read');
[$c, , $e] = $get('id=999999');
check($c === 404 && $e === 'not_found', "an id nobody has: 404 not_found ({$c} {$e})");
foreach (['id=0', 'id=abc', 'id=-3', 'id='] as $bad) {
    [$c, , $e] = $get($bad);
    check($c === 422 && $e === 'invalid', "?{$bad}: 422 invalid ({$c} {$e})");
}

// ---------------------------------------------------------------- the rest of the endpoint
[$c] = http('GET', '/api/v1/directory/members.php?limit=5');
check($c === 401, "no token: 401 ({$c})");
[$c, $j] = http('PATCH', '/api/v1/directory/members.php?id=' . $m['eve'], $auth + ['X-Acting-Member' => '1'], ['job_title' => 'Baker']);
check($c === 200 && ($j['member']['job_title'] ?? '') === 'Baker', "PATCH ?id= still changes a member ({$c})");
[$c, $j] = http('GET', '/api/v1/directory/changes.php', $auth);
check($c === 200 && count($j['members'] ?? []) === 13, 'the change feed still lists every member');
finish();
