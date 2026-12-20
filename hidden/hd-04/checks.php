<?php
require __DIR__ . '/lib.php';
$W = world();
$owner = as_member(1); $lena = as_member(28); $marco = as_member(27);
function tag(string $slug, string $label = ''): int { return (int) one('INSERT INTO tags (slug, label) VALUES (:s, :l) RETURNING id', ['s' => $slug, 'l' => $label ?: ucfirst($slug)]); }
function tagged(int $ticket, int ...$tags): void { foreach ($tags as $g) { q('INSERT INTO ticket_tags (ticket_id, tag_id) VALUES (:t, :g)', ['t' => $ticket, 'g' => $g]); } }
function tags_of(int $ticket): array { return array_column(q('SELECT g.slug FROM ticket_tags tt JOIN tags g ON g.id = tt.tag_id WHERE tt.ticket_id = :t ORDER BY g.slug', ['t' => $ticket]), 'slug'); }
function tag_row(int $id): ?array { return q('SELECT * FROM tags WHERE id = :i', ['i' => $id])[0] ?? null; }
function sqlstate(callable $fn): string { try { pdo()->beginTransaction(); $fn(); pdo()->rollBack(); return 'none'; } catch (PDOException $e) { if (pdo()->inTransaction()) { pdo()->rollBack(); } return (string) $e->getCode(); } }
$T = [$W['t_jo'], $W['t_jo2'], $W['t_fac'], $W['t_p1'], $W['t_p2']];

echo "== the SQL function\n";
$a = tag('smoke-printers'); $b = tag('smoke-printer'); $c = tag('smoke-other');
tagged($T[0], $a); tagged($T[1], $a, $b); tagged($T[2], $b); tagged($T[3], $a, $c);
chk('hd_merge_tags(source, target) exists, is callable by the application role, and answers how many tickets GAINED the target (2 of the 3 that had the source)', fn () => (int) one('SELECT hd_merge_tags(:s, :t)', ['s' => $a, 't' => $b]) === 2);
chk('a ticket that had only the source now has the target', fn () => tags_of($T[0]) === ['smoke-printer']);
chk('a ticket that had both has the target once', fn () => tags_of($T[1]) === ['smoke-printer'] && (int) one('SELECT count(*) FROM ticket_tags WHERE ticket_id = :t', ['t' => $T[1]]) === 1);
chk('a ticket\'s other tags are untouched', fn () => tags_of($T[3]) === ['smoke-other', 'smoke-printer'] && tags_of($T[2]) === ['smoke-printer']);
chk('the source tag is deleted, with no ticket_tags row left behind', fn () => tag_row($a) === null && (int) one('SELECT count(*) FROM ticket_tags WHERE tag_id = :a', ['a' => $a]) === 0);
chk('the target\'s usage_count is its real number of tickets (4)', fn () => (int) tag_row($b)['usage_count'] === 4 && (int) one('SELECT count(*) FROM ticket_tags WHERE tag_id = :b', ['b' => $b]) === 4);
chk('an unrelated tag\'s usage_count is unchanged', fn () => (int) tag_row($c)['usage_count'] === 1);
chk('the target keeps its own slug and label', fn () => tag_row($b)['slug'] === 'smoke-printer' && tag_row($b)['label'] === 'Smoke-printer');
chk('merging a tag into itself is refused with SQLSTATE P0001 and changes nothing', fn () => sqlstate(fn () => one('SELECT hd_merge_tags(:s, :t)', ['s' => $b, 't' => $b])) === 'P0001' && tag_row($b) !== null && (int) tag_row($b)['usage_count'] === 4);
chk('an unknown source is refused with SQLSTATE P0001', fn () => sqlstate(fn () => one('SELECT hd_merge_tags(:s, :t)', ['s' => 999999, 't' => $b])) === 'P0001');
chk('an unknown target is refused with SQLSTATE P0001 and the source survives with its tickets', function () use ($c, $T) { return sqlstate(fn () => one('SELECT hd_merge_tags(:s, :t)', ['s' => $c, 't' => 999999])) === 'P0001' && tag_row($c) !== null && tags_of($T[3]) === ['smoke-other', 'smoke-printer']; });
chk('a source no ticket carries merges as 0 and is deleted', function () use ($b) { $e = tag('smoke-empty'); return (int) one('SELECT hd_merge_tags(:s, :t)', ['s' => $e, 't' => $b]) === 0 && tag_row($e) === null && (int) tag_row($b)['usage_count'] === 4; });
chk('merging into a target no ticket carries yet moves every ticket (usage_count = moved)', function () use ($b) { $n = tag('smoke-fresh'); $moved = (int) one('SELECT hd_merge_tags(:s, :t)', ['s' => $b, 't' => $n]); return $moved === 4 && (int) tag_row($n)['usage_count'] === 4 && tag_row($b) === null; });
chk('the views follow: mcp_tickets.tags shows the target slug', fn () => str_contains((string) one('SELECT tags::text FROM mcp_tickets WHERE ticket_id = :t', ['t' => $T[0]]), 'smoke-fresh'));

echo "== the handler\n";
function vip_of(int $ticket): array { return array_values(array_filter(tags_of($ticket), static fn (string $g): bool => str_starts_with($g, 'smoke-vip'))); }
$x = tag('smoke-vip-old', 'VIP (old)'); $y = tag('smoke-vip', 'VIP'); tagged($T[0], $x); tagged($T[1], $x, $y); tagged($T[4], $y);
$P = '/settings/vocabulary/tag-merge.php';
chk('GET is refused (405)', fn () => req('GET', $P . "?tag=$x&into=$y", ['jar' => $owner])['code'] === 405);
chk('nobody signed in: 401 (JSON)', fn () => req('POST', $P, ['headers' => JSONH, 'form' => ['tag' => $x, 'into' => $y]])['code'] === 401);
chk('no CSRF token: 403', fn () => req('POST', $P, ['jar' => $owner, 'headers' => JSONH, 'form' => ['tag' => $x, 'into' => $y]])['code'] === 403);
chk('support staff (no settings.manage): 403', fn () => act($marco, $P, ['tag' => $x, 'into' => $y])[0] === 403);
chk('a lead (tickets.manage but not settings.manage): 403', fn () => act($lena, $P, ['tag' => $x, 'into' => $y])[0] === 403);
chk('`tag` left out: 422', fn () => act($owner, $P, ['into' => $y])[0] === 422);
chk('`into` left out: 422', fn () => act($owner, $P, ['tag' => $x])[0] === 422);
chk('an unknown source: 404', fn () => act($owner, $P, ['tag' => 999999, 'into' => $y])[0] === 404);
chk('an unknown target: 404', fn () => act($owner, $P, ['tag' => $x, 'into' => 999999])[0] === 404);
chk('into itself: 422', fn () => act($owner, $P, ['tag' => $x, 'into' => $x])[0] === 422);
chk('every refusal above left the tags, the tickets and the log alone', fn () => tag_row($x) !== null && vip_of($T[1]) === ['smoke-vip', 'smoke-vip-old'] && (int) tag_row($y)['usage_count'] === 2 && activity('tag.merge') === []);
$since = last_activity_id();
[$code, $body] = act($owner, $P, ['tag' => $x, 'into' => $y]);
chk('the admin merges: 200 {ok: true}', fn () => $code === 200 && ($body['ok'] ?? null) === true);
chk('the answer carries record_id = the TARGET tag and tickets_moved = 1', fn () => ($body['record_id'] ?? null) === $y && ($body['tickets_moved'] ?? null) === 1);
chk('`did` is a sentence naming both labels', fn () => str_contains((string) ($body['did'] ?? ''), 'VIP (old)') && str_contains((string) ($body['did'] ?? ''), 'VIP'));
chk('`location` goes back to the vocabulary screen', fn () => str_starts_with((string) ($body['location'] ?? ''), '/settings/vocabulary/'));
chk('the tickets carry the target; the source is gone; the usage count is real (3)', fn () => vip_of($T[0]) === ['smoke-vip'] && vip_of($T[1]) === ['smoke-vip'] && vip_of($T[4]) === ['smoke-vip'] && in_array('smoke-fresh', tags_of($T[0]), true) && tag_row($x) === null && (int) tag_row($y)['usage_count'] === 3);
chk('one activity row `tag.merge` on the target tag, by the admin, source web', function () use ($since, $y) {
    $rows = activity('tag.merge', $since);
    return count($rows) === 1 && $rows[0]['entity_type'] === 'tag' && (int) $rows[0]['entity_id'] === $y && (int) $rows[0]['actor_member_id'] === 1 && $rows[0]['source'] === 'web';
});
chk('the row records before.slug (the source), after.merged_into (the target\'s slug) and after.tickets_moved', function () use ($since) {
    $r = activity('tag.merge', $since)[0] ?? [];
    $b = json_decode((string) ($r['before'] ?? '{}'), true); $a = json_decode((string) ($r['after'] ?? '{}'), true);
    return ($b['slug'] ?? '') === 'smoke-vip-old' && ($a['merged_into'] ?? '') === 'smoke-vip' && ($a['tickets_moved'] ?? null) === 1;
});
chk('merging the same source again: 404 (it no longer exists)', fn () => act($owner, $P, ['tag' => $x, 'into' => $y])[0] === 404);
chk('a browser form POST is redirected (302) to the tags tab with the notice key tag_merged', function () use ($owner, $y) {
    $z = tag('smoke-vip-dup');
    [$c, $r] = act_html($owner, '/settings/vocabulary/tag-merge.php', ['tag' => $z, 'into' => $y]);
    return $c === 302 && str_contains($r['location'], '/settings/vocabulary/') && str_contains($r['location'], 'tab=tags') && str_contains($r['location'], 'notice=tag_merged') && tag_row($z) === null;
});
chk('an HTMX POST answers 200 with HX-Location (no redirect body)', function () use ($owner, $y) {
    $z = tag('smoke-vip-dup2');
    [$c, $html, $h] = hx($owner, '/settings/vocabulary/tag-merge.php', ['tag' => $z, 'into' => $y]);
    return $c === 200 && stripos($h, 'HX-Location:') !== false && tag_row($z) === null;
});
chk('the vocabulary screen shows the notice "The tags were merged."', fn () => str_contains(page($owner, '/settings/vocabulary/?tab=tags&notice=tag_merged')['body'], 'The tags were merged.'));
chk('the tags tab still lists the target with its usage', function () use ($owner, $y) { [$c, $d] = screen($owner, '/settings/vocabulary/?tab=tags'); return $c === 200 && str_contains(json_encode($d), 'smoke-vip'); });
finish();
