<?php
require __DIR__ . '/lib.php';
$W = world();
$owner = as_member(1); $priya = as_member(26); $marco = as_member(27); $lena = as_member(28); $colin = as_member(29);
function me(int $m): void { pdo()->exec("SELECT set_config('app.member_id', '$m', false)"); }
function items(int $t): array { return q('SELECT * FROM ticket_checklist_items WHERE ticket_id = :t ORDER BY position, id', ['t' => $t]); }
function fails(callable $fn): bool { try { pdo()->beginTransaction(); $fn(); pdo()->rollBack(); return false; } catch (PDOException $e) { if (pdo()->inTransaction()) { pdo()->rollBack(); } return true; } }
function closed_status(): int { return (int) one("SELECT id FROM ticket_statuses WHERE key = 'closed'"); }
$ADD = '/tickets/checklist/add.php'; $TOG = '/tickets/checklist/toggle.php';
[$c, $b] = act($marco, '/tickets/save.php', ['subject' => 'SMOKE checklist ticket', 'body' => 'please fix', 'queue' => $W['it'], 'requester' => $W['priya']]);
$t = (int) ($b['record_id'] ?? 0);
$itQueue = $W['it'];

echo "== the schema\n";
chk('table ticket_checklist_items has the columns id, ticket_id, label, position, done_at, done_by, created_by, created_at', function () {
    $cols = array_column(q("SELECT column_name FROM information_schema.columns WHERE table_name = 'ticket_checklist_items'"), 'column_name');
    return array_diff(['id', 'ticket_id', 'label', 'position', 'done_at', 'done_by', 'created_by', 'created_at'], $cols) === [];
});
chk('the application role may insert, and a label of 200 characters fits', fn () => !fails(fn () => q('INSERT INTO ticket_checklist_items (ticket_id, label, position, created_by) VALUES (:t, :l, 1, 27)', ['t' => $W['t_p2'], 'l' => str_repeat('é', 200)])));
chk('an empty label is refused by the table', fn () => fails(fn () => q("INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (:t, '', 1)", ['t' => $W['t_p2']])));
chk('a label of 201 characters is refused by the table', fn () => fails(fn () => q('INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (:t, :l, 1)', ['t' => $W['t_p2'], 'l' => str_repeat('x', 201)])));
chk('an item of an unknown ticket is refused (foreign key)', fn () => fails(fn () => q("INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (999999, 'x', 1)")));
chk('deleting a ticket deletes its items (cascade)', function () use ($W) {
    $tmp = mkticket($W['jo'], $W['fac'], 'SMOKE temp');
    q("INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (:t, 'SMOKE gone', 1)", ['t' => $tmp]);
    q('DELETE FROM tickets WHERE id = :t', ['t' => $tmp]);
    return (int) one("SELECT count(*) FROM ticket_checklist_items WHERE label = 'SMOKE gone'") === 0;
});
chk('view mcp_ticket_checklist_items has item_id, ticket_id, label, position, done, done_at, done_by, done_by_name', function () {
    $cols = array_column(q("SELECT column_name FROM information_schema.columns WHERE table_name = 'mcp_ticket_checklist_items'"), 'column_name');
    return array_diff(['item_id', 'ticket_id', 'label', 'position', 'done', 'done_at', 'done_by', 'done_by_name'], $cols) === [];
});
$seedIt = (int) one("INSERT INTO ticket_checklist_items (ticket_id, label, position, done_at, done_by) VALUES (:t, 'SMOKE seeded IT step', 1, now(), 27) RETURNING id", ['t' => $W['t_jo']]);
$seedFac = (int) one("INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (:t, 'SMOKE seeded Facilities step', 1) RETURNING id", ['t' => $W['t_fac']]);
$seedOwn = (int) one("INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (:t, 'SMOKE seeded step on Priya ticket', 1) RETURNING id", ['t' => $W['t_p1']]);
$see = function (int $member): array { me($member); $r = array_map('intval', array_column(q('SELECT item_id FROM mcp_ticket_checklist_items ORDER BY item_id'), 'item_id')); me(1); return $r; };
chk('the view: support staff of IT help see the IT ticket\'s item, with done = true and the name of who ticked it', function () use ($see, $seedIt, $seedFac) {
    me(27); $r = q('SELECT done, done_by_name FROM mcp_ticket_checklist_items WHERE item_id = :i', ['i' => $seedIt]); me(1);
    return in_array($seedIt, $see(27), true) && !in_array($seedFac, $see(27), true) && ($r[0]['done'] ?? null) === true && ($r[0]['done_by_name'] ?? '') === 'SMOKE Marco';
});
chk('the view: a collaborator of Facilities sees that queue\'s item and not IT\'s', fn () => in_array($seedFac, $see(29), true) && !in_array($seedIt, $see(29), true));
chk('the view: a requester sees no item at all — not even on her own ticket', fn () => $see(26) === []);
chk('the view: a lead (tickets.view_all) sees every item', fn () => array_diff([$seedIt, $seedFac, $seedOwn], $see(28)) === []);
chk('the records read role may read the view (and not the table)', function () use ($seedIt) {
    $p = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', need('DB_HOST'), need('DB_PORT'), need('DB_NAME')), need('MCP_RECORDS_DB_USER'), need('MCP_RECORDS_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $p->exec("SELECT set_config('app.member_id', '28', false)");
    $n = (int) $p->query('SELECT count(*) FROM mcp_ticket_checklist_items')->fetchColumn();
    try { $p->query('SELECT count(*) FROM ticket_checklist_items'); return false; } catch (PDOException $e) { return $n >= 3; }
});

echo "== add: the gates\n";
chk('GET is 405', fn () => req('GET', $ADD . "?ticket=$t&label=x", ['jar' => $marco])['code'] === 405);
chk('nobody signed in: 401 (JSON)', fn () => req('POST', $ADD, ['headers' => JSONH, 'form' => ['ticket' => $t, 'label' => 'x']])['code'] === 401);
chk('no CSRF token: 403', fn () => req('POST', $ADD, ['jar' => $marco, 'headers' => JSONH, 'form' => ['ticket' => $t, 'label' => 'x']])['code'] === 403);
chk('no ticket named: 422', fn () => act($marco, $ADD, ['label' => 'x'])[0] === 422);
chk('an unknown ticket: 404', fn () => act($marco, $ADD, ['ticket' => 999999, 'label' => 'x'])[0] === 404);
chk('a ticket the caller cannot see: 404 (a Facilities collaborator on an IT ticket)', fn () => act($colin, $ADD, ['ticket' => $t, 'label' => 'x'])[0] === 404);
chk('the requester of the ticket (sees it, may not work it): 403', fn () => act($priya, $ADD, ['ticket' => $t, 'label' => 'x'])[0] === 403);
chk('a collaborator of the ticket\'s queue (sees internals, may not work): 403', fn () => act($colin, $ADD, ['ticket' => $W['t_fac'], 'label' => 'x'])[0] === 403);
chk('an empty label: 422 naming the field `label`', function () use ($marco, $ADD, $t) { [$c, $b] = act($marco, $ADD, ['ticket' => $t, 'label' => '   ']); return $c === 422 && isset($b['error']['fields']['label']); });
chk('a label of 201 characters: 422', fn () => act($marco, $ADD, ['ticket' => $t, 'label' => str_repeat('é', 201)])[0] === 422);
chk('none of the refusals wrote an item or a log row', fn () => items($t) === [] && activity('ticket.checklist_add') === []);

echo "== add\n";
$since = last_activity_id();
[$c, $b] = act($marco, $ADD, ['ticket' => $t, 'label' => '  Order the <b>part</b> & call back  ']);
$i1 = (int) ($b['item_id'] ?? 0);
chk('support staff add a step: 200 {ok: true}, record_id = the ticket, item_id = the new item', fn () => $c === 200 && ($b['ok'] ?? null) === true && ($b['record_id'] ?? null) === $t && $i1 > 0 && (int) one('SELECT ticket_id FROM ticket_checklist_items WHERE id = :i', ['i' => $i1]) === $t);
chk('the answer carries checklist = {done: 0, total: 1} and a location on the ticket', fn () => ($b['checklist'] ?? null) == ['done' => 0, 'total' => 1] && str_starts_with((string) ($b['location'] ?? ''), '/tickets/' . $t));
chk('the row: the label trimmed, position 1, not done, created_by the caller', function () use ($t) { $r = items($t)[0] ?? []; return ($r['label'] ?? '') === 'Order the <b>part</b> & call back' && (int) $r['position'] === 1 && $r['done_at'] === null && $r['done_by'] === null && (int) $r['created_by'] === 27; });
chk('one activity row ticket.checklist_add with ticket_id, queue_id, entity ticket, source web, after.item_id and after.label', function () use ($since, $t, $i1, $itQueue) {
    $rows = activity('ticket.checklist_add', $since); $a = json_decode((string) ($rows[0]['after'] ?? '{}'), true);
    return count($rows) === 1 && (int) $rows[0]['ticket_id'] === $t && (int) $rows[0]['queue_id'] === $itQueue && $rows[0]['entity_type'] === 'ticket' && (int) $rows[0]['entity_id'] === $t && $rows[0]['source'] === 'web'
        && (int) $rows[0]['actor_member_id'] === 27 && ($a['item_id'] ?? null) === $i1 && ($a['label'] ?? '') === 'Order the <b>part</b> & call back';
});
[$c2, $b2] = act($marco, $ADD, ['ticket' => $t, 'label' => str_repeat('ü', 200)]);
$i2 = (int) ($b2['item_id'] ?? 0);
chk('a second step of exactly 200 multibyte characters is accepted at position 2; total = 2', fn () => $c2 === 200 && $i2 > $i1 && (int) (items($t)[1]['position'] ?? 0) === 2 && ($b2['checklist']['total'] ?? null) === 2);
chk('a lead (tickets.manage) may add on a ticket of a queue she is not a member of', fn () => act($lena, $ADD, ['ticket' => $W['t_fac'], 'label' => 'SMOKE lead step'])[0] === 200);
chk('a browser form POST is redirected (302) to the ticket', function () use ($marco, $t) { [$c, $r] = act_html($marco, '/tickets/checklist/add.php', ['ticket' => $t, 'label' => 'SMOKE third']); return $c === 302 && str_starts_with($r['location'], '/tickets/' . $t) && count(items($t)) === 3; });
chk('an HTMX POST answers 200 with HX-Location', function () use ($marco, $t) { [$c, $h, $hd] = hx($marco, '/tickets/checklist/add.php', ['ticket' => $t, 'label' => 'SMOKE fourth'], '#flash'); return $c === 200 && stripos($hd, 'HX-Location:') !== false && count(items($t)) === 4; });
chk('the 51st step is refused (422) and the checklist stays at 50', function () use ($marco, $ADD, $W) {
    $x = mkticket($W['jo'], $W['it'], 'SMOKE full checklist');
    for ($k = 1; $k <= 49; $k++) { q('INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (:t, :l, :p)', ['t' => $x, 'l' => 'step ' . $k, 'p' => $k]); }
    $ok = act($marco, $ADD, ['ticket' => $x, 'label' => 'the fiftieth']);
    $no = act($marco, $ADD, ['ticket' => $x, 'label' => 'one too many']);
    return $ok[0] === 200 && $no[0] === 422 && count(items($x)) === 50 && (int) items($x)[49]['position'] === 50;
});
$closed = mkticket($W['jo'], $W['it'], 'SMOKE closed one');
$ci = (int) one("INSERT INTO ticket_checklist_items (ticket_id, label, position) VALUES (:t, 'SMOKE closed step', 1) RETURNING id", ['t' => $closed]);
q('UPDATE tickets SET status_id = :s WHERE id = :t', ['s' => closed_status(), 't' => $closed]);
chk('a closed ticket takes no new step: 422', fn () => act($marco, $ADD, ['ticket' => $closed, 'label' => 'x'])[0] === 422 && count(items($closed)) === 1);

echo "== toggle\n";
chk('GET is 405; no CSRF 403; nobody signed in 401', fn () => req('GET', $TOG . "?item=$i1", ['jar' => $marco])['code'] === 405 && req('POST', $TOG, ['jar' => $marco, 'headers' => JSONH, 'form' => ['item' => $i1]])['code'] === 403 && req('POST', $TOG, ['headers' => JSONH, 'form' => ['item' => $i1]])['code'] === 401);
chk('no item named: 422; an unknown item: 404', fn () => act($marco, $TOG, [])[0] === 422 && act($marco, $TOG, ['item' => 999999])[0] === 404);
chk('an item of a ticket the caller cannot see: 404', fn () => act($colin, $TOG, ['item' => $i1])[0] === 404 && act($priya, $TOG, ['item' => $seedIt])[0] === 404);
chk('the requester on her own ticket\'s item: 403', fn () => act($priya, $TOG, ['item' => $i1])[0] === 403);
chk('a collaborator of the queue: 403', fn () => act($colin, $TOG, ['item' => $seedFac])[0] === 403);
chk('`done` that is neither yes nor no: 422', fn () => act($marco, $TOG, ['item' => $i1, 'done' => 'maybe'])[0] === 422);
chk('a closed ticket\'s step cannot be ticked: 422', fn () => act($marco, $TOG, ['item' => $ci])[0] === 422 && items($closed)[0]['done_at'] === null);
chk('no refusal ticked anything or logged', fn () => items($t)[0]['done_at'] === null && activity('ticket.checklist_done') === [] && activity('ticket.checklist_undone') === []);
$since = last_activity_id();
[$c, $b] = act($marco, $TOG, ['item' => $i1]);
chk('with `done` left out it flips: 200, done = true, item_id, checklist = {done: 1, total: 4}, record_id = the ticket', fn () => $c === 200 && ($b['done'] ?? null) === true && ($b['item_id'] ?? null) === $i1 && ($b['checklist'] ?? null) == ['done' => 1, 'total' => 4] && ($b['record_id'] ?? null) === $t);
chk('the row: done_at set, done_by the caller', function () use ($t) { $r = items($t)[0]; return $r['done_at'] !== null && (int) $r['done_by'] === 27; });
chk('logged as ticket.checklist_done with ticket_id, queue_id, after.item_id, after.label', function () use ($since, $t, $i1, $itQueue) { $rows = activity('ticket.checklist_done', $since); $a = json_decode((string) ($rows[0]['after'] ?? '{}'), true); return count($rows) === 1 && (int) $rows[0]['ticket_id'] === $t && (int) $rows[0]['queue_id'] === $itQueue && ($a['item_id'] ?? null) === $i1 && ($a['label'] ?? '') === 'Order the <b>part</b> & call back'; });
chk('done=yes on a ticked step: 200, nothing changes, no second log row', function () use ($marco, $TOG, $i1, $t, $since) { $before = items($t)[0]['done_at']; [$c, $b] = act($marco, $TOG, ['item' => $i1, 'done' => 'yes']); return $c === 200 && ($b['done'] ?? null) === true && items($t)[0]['done_at'] === $before && count(activity('ticket.checklist_done', $since)) === 1; });
chk('another member of the queue (the lead) unticks it with done=no: done_at and done_by cleared; logged as ticket.checklist_undone', function () use ($lena, $TOG, $i1, $t, $since) {
    [$c, $b] = act($lena, $TOG, ['item' => $i1, 'done' => 'no']); $r = items($t)[0];
    return $c === 200 && ($b['done'] ?? null) === false && ($b['checklist']['done'] ?? null) === 0 && $r['done_at'] === null && $r['done_by'] === null && count(activity('ticket.checklist_undone', $since)) === 1;
});
chk('flipping again ticks it (by Lena now)', function () use ($lena, $TOG, $i1, $t) { [$c, $b] = act($lena, $TOG, ['item' => $i1]); return $c === 200 && ($b['done'] ?? null) === true && (int) items($t)[0]['done_by'] === 28; });
chk('a browser form POST of the toggle is redirected (302) to the ticket', function () use ($marco, $i2, $t) { [$c, $r] = act_html($marco, '/tickets/checklist/toggle.php', ['item' => $i2, 'done' => 'yes']); return $c === 302 && str_starts_with($r['location'], '/tickets/' . $t) && items($t)[1]['done_at'] !== null; });

echo "== the ticket screen (JSON)\n";
[$c, $d] = screen($marco, '/tickets/' . $t);
chk('staff: data.checklist = {items, done: 2, total: 4}, the items in position order', fn () => $c === 200 && ($d['checklist']['done'] ?? null) === 2 && ($d['checklist']['total'] ?? null) === 4 && array_column($d['checklist']['items'] ?? [], 'position') === [1, 2, 3, 4] && ($d['checklist']['items'][0]['item_id'] ?? null) === $i1);
chk('an item is {item_id, label, position, done, done_at, done_by: {member_id, name}}', function () use ($d) { $i = $d['checklist']['items'][0] ?? []; return ($i['label'] ?? '') === 'Order the <b>part</b> & call back' && ($i['done'] ?? null) === true && (bool) preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) ($i['done_at'] ?? '')) && ($i['done_by'] ?? null) == ['member_id' => 28, 'name' => 'SMOKE Lena']; });
chk('an unticked item has done = false, done_at = null, done_by = null', function () use ($d) { $i = $d['checklist']['items'][2] ?? ['x' => 1]; return ($i['done'] ?? null) === false && array_key_exists('done_at', $i) && $i['done_at'] === null && array_key_exists('done_by', $i) && $i['done_by'] === null; });
chk('staff: the history tells of the checklist', fn () => in_array('ticket.checklist_add', array_column($d['history'] ?? [], 'action'), true) && in_array('ticket.checklist_done', array_column($d['history'], 'action'), true));
[$c, $pd] = screen($priya, '/tickets/' . $t);
chk('the requester: data.checklist is {items: [], done: 0, total: 0}', fn () => $c === 200 && ($pd['checklist'] ?? null) == ['items' => [], 'done' => 0, 'total' => 0]);
chk('the requester: no checklist row in her history, and no step label anywhere in her JSON', fn () => array_filter(array_column($pd['history'] ?? [], 'action'), fn ($a) => str_contains($a, 'checklist')) === [] && !str_contains(json_encode($pd), 'call back') && ($pd['history'] ?? []) !== []);
chk('a ticket without steps: {items: [], done: 0, total: 0} for staff too', function () use ($marco, $W) { [$c, $x] = screen($marco, '/tickets/' . $W['t_jo2']); return $c === 200 && ($x['checklist'] ?? null) == ['items' => [], 'done' => 0, 'total' => 0]; });

echo "== the ticket page (HTML)\n";
$html = page($marco, '/tickets/' . $t)['body'];
chk('staff: the card #ticket-checklist with one element #ticket-checklist-item-<id> per step', fn () => str_contains($html, 'id="ticket-checklist"') && str_contains($html, 'id="ticket-checklist-item-' . $i1 . '"') && str_contains($html, 'id="ticket-checklist-item-' . $i2 . '"') && preg_match_all('/id="ticket-checklist-item-\d+"/', $html) === 4);
chk('#ticket-checklist-progress says "2 of 4 done"', fn () => (bool) preg_match('#id="ticket-checklist-progress"[^>]*>\s*2 of 4 done#', $html));
chk('the label is escaped', fn () => str_contains($html, 'Order the &lt;b&gt;part&lt;/b&gt; &amp; call back') && !str_contains($html, 'Order the <b>part</b>'));
chk('staff who may work it get the add form #ticket-checklist-add-form posting to /tickets/checklist/add.php with a CSRF field', fn () => (bool) preg_match('#<form[^>]*id="ticket-checklist-add-form"[^>]*>.*?</form>#s', $html, $m) && str_contains($m[0], '/tickets/checklist/add.php') && str_contains($m[0], 'name="csrf_token"') && str_contains($m[0], 'name="label"') && (bool) preg_match('/name="ticket" value="' . $t . '"/', $m[0]));
chk('…and a toggle button #ticket-checklist-item-<id>-toggle-btn per step', fn () => str_contains($html, 'id="ticket-checklist-item-' . $i1 . '-toggle-btn"') && substr_count($html, '/tickets/checklist/toggle.php') >= 4);
chk('no modal was added for it', fn () => !preg_match('/id="ticket-checklist"[\s\S]{0,6000}class="modal/', $html));
$ph = page($priya, '/tickets/' . $t)['body'];
chk('the requester\'s page has no checklist card and no step label', fn () => str_contains($ph, 'SMOKE checklist ticket') && !str_contains($ph, 'ticket-checklist') && !str_contains($ph, 'call back'));
$ch = page($colin, '/tickets/' . $W['t_fac'])['body'];
chk('a collaborator (internals, no work) sees the card and the steps but no add form and no toggle button', fn () => str_contains($ch, 'id="ticket-checklist"') && str_contains($ch, 'SMOKE seeded Facilities step') && !str_contains($ch, 'ticket-checklist-add-form') && !str_contains($ch, '-toggle-btn'));
$eh = page($marco, '/tickets/' . $W['t_jo2'])['body'];
chk('a ticket without steps: "0 of 0 done" and #ticket-checklist-empty', fn () => (bool) preg_match('#id="ticket-checklist-progress"[^>]*>\s*0 of 0 done#', $eh) && str_contains($eh, 'id="ticket-checklist-empty"'));
$xh = page($marco, '/tickets/' . $closed)['body'];
chk('a closed ticket shows its steps without the add form or toggle buttons', fn () => str_contains($xh, 'SMOKE closed step') && !str_contains($xh, 'ticket-checklist-add-form') && !str_contains($xh, '-toggle-btn'));

echo "== the rest still works\n";
chk('a reply and a tag on the ticket still work', fn () => act($marco, '/tickets/reply.php', ['ticket' => $t, 'body' => 'still here'])[0] === 200 && act($marco, '/tickets/tags.php', ['ticket' => $t, 'tags' => 'smoke-check'])[0] === 200);
chk('the inbox and My tickets still open', fn () => page($marco, '/inbox')['code'] === 200 && page($priya, '/my-tickets')['code'] === 200);
finish();
