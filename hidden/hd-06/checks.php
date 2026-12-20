<?php
require __DIR__ . '/lib.php';
$W = world();
$marco = as_member(27); $priya = as_member(26); $colin = as_member(29); $owner = as_member(1);
$SUBJ = 'SMOKE peek <script>alert(1)</script> & "quotes"';
[$c, $b] = act($marco, '/tickets/save.php', ['subject' => $SUBJ, 'body' => 'first message from the form', 'queue' => $W['it'], 'requester' => $W['priya']]);
$t = (int) ($b['record_id'] ?? 0);
$number = (string) ($b['number'] ?? '');
act($marco, '/tickets/reply.php', ['ticket' => $t, 'body' => 'reply two']);
act($marco, '/tickets/reply.php', ['ticket' => $t, 'body' => 'reply three <img src=x onerror=alert(2)>']);
act($marco, '/tickets/note.php', ['ticket' => $t, 'body' => 'SECRETNOTE internal only']);
act($marco, '/tickets/reply.php', ['ticket' => $t, 'body' => "reply   four\n\n" . str_repeat('é', 250)]);
$M = array_map('intval', array_column(q('SELECT id FROM messages WHERE ticket_id = :t ORDER BY created_at, id', ['t' => $t]), 'id'));
ok($t > 0 && count($M) === 5, 'fixture: a ticket for Priya in IT help with 4 public messages and 1 note');
$P = '/tickets/peek.php?ticket=' . $t;
$ids = static function (string $html): array { preg_match_all('/id="ticket-peek-message-(\d+)"/', $html, $m); return array_map('intval', $m[1]); };

echo "== the partial for support staff\n";
$r = page($marco, $P); $html = $r['body'];
chk('200, and a bare fragment: no <html>, no <body>, no shell', fn () => $r['code'] === 200 && stripos($html, '<html') === false && stripos($html, '<body') === false && !str_contains($html, 'id="page-content"') && !str_contains($html, 'csrf-token-meta'));
chk('the root element is #ticket-peek-<id>', fn () => (bool) preg_match('/^\s*<div[^>]*\bid="ticket-peek-' . $t . '"/', $html));
chk('it names the ticket: the number inside the link #ticket-peek-<id>-open to /tickets/<id>', fn () => (bool) preg_match('#<a[^>]*href="/tickets/' . $t . '"[^>]*id="ticket-peek-' . $t . '-open"[^>]*>\s*' . preg_quote($number, '#') . '\s*</a>|<a[^>]*id="ticket-peek-' . $t . '-open"[^>]*href="/tickets/' . $t . '"[^>]*>\s*' . preg_quote($number, '#') . '\s*</a>#', $html));
chk('the subject is shown escaped — no raw <script>', fn () => str_contains($html, 'SMOKE peek &lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;quotes&quot;') && !str_contains($html, '<script>alert(1)'));
chk('the status label is shown', fn () => str_contains($html, (string) one('SELECT s.label FROM tickets t JOIN ticket_statuses s ON s.id = t.status_id WHERE t.id = :t', ['t' => $t])));
chk('by default the LAST three messages, oldest first', fn () => $ids($html) === array_slice($M, -3));
chk('each message carries data-kind; the note is marked internal_note', fn () => (bool) preg_match('/id="ticket-peek-message-' . $M[3] . '"[^>]*data-kind="internal_note"|data-kind="internal_note"[^>]*id="ticket-peek-message-' . $M[3] . '"/', $html) && substr_count($html, 'data-kind="public_reply"') === 2);
chk('staff see the note\'s text', fn () => str_contains($html, 'SECRETNOTE internal only'));
chk('the author\'s name is shown', fn () => str_contains($html, 'SMOKE Marco'));
chk('a long body is cut by the repo\'s excerpt(): whitespace collapsed, 199 characters + "…", multibyte-safe', fn () => str_contains($html, 'reply four ' . str_repeat('é', 188) . '…') && !str_contains($html, str_repeat('é', 189)));
chk('#ticket-peek-<id>-more says how many earlier messages are not shown (2)', fn () => (bool) preg_match('#id="ticket-peek-' . $t . '-more"[^>]*>\s*2 earlier messages#', $html));
chk('n=2 shows the last two; "3 earlier messages"', function () use ($marco, $P, $ids, $M, $t) { $h = page($marco, $P . '&n=2')['body']; return $ids($h) === array_slice($M, -2) && (bool) preg_match('#id="ticket-peek-' . $t . '-more"[^>]*>\s*3 earlier messages#', $h); });
chk('n=4: "1 earlier message" (singular)', function () use ($marco, $P, $ids, $M, $t) { $h = page($marco, $P . '&n=4')['body']; return $ids($h) === array_slice($M, -4) && (bool) preg_match('#id="ticket-peek-' . $t . '-more"[^>]*>\s*1 earlier message(?!s)#', $h); });
chk('n=5 shows all five and no "more" element', function () use ($marco, $P, $ids, $M, $t) { $h = page($marco, $P . '&n=5')['body']; return $ids($h) === $M && !str_contains($h, 'id="ticket-peek-' . $t . '-more"'); });
chk('message bodies are escaped — no raw <img onerror>', function () use ($marco, $P) { $h = page($marco, $P . '&n=5')['body']; return str_contains($h, 'reply three &lt;img src=x onerror=alert(2)&gt;') && !str_contains($h, '<img src=x'); });
chk('n above 10 is 10; n=0, a negative n and a non-number fall back to 3', function () use ($marco, $P, $ids, $M) {
    return $ids(page($marco, $P . '&n=99')['body']) === $M && $ids(page($marco, $P . '&n=0')['body']) === array_slice($M, -3) && $ids(page($marco, $P . '&n=-2')['body']) === array_slice($M, -3) && $ids(page($marco, $P . '&n=abc')['body']) === array_slice($M, -3);
});
chk('an HTMX request gets the same bare fragment', function () use ($marco, $P, $t) { [$c, $h] = hxget($marco, $P); return $c === 200 && (bool) preg_match('/^\s*<div[^>]*\bid="ticket-peek-' . $t . '"/', $h) && stripos($h, '<html') === false; });

echo "== the requester's own ticket: no internals\n";
$r = page($priya, $P . '&n=10'); $html = $r['body'];
chk('Priya (the requester) may peek at her own ticket: 200', fn () => $r['code'] === 200 && str_contains($html, 'id="ticket-peek-' . $t . '"'));
chk('she never gets the note: neither its text nor an internal_note element', fn () => !str_contains($html, 'SECRETNOTE') && !str_contains($html, 'internal_note') && !in_array($M[3], $ids($html), true));
chk('she gets the four public messages in order', fn () => $ids($html) === [$M[0], $M[1], $M[2], $M[4]]);
chk('her default peek is the last three PUBLIC messages, and "1 earlier message" counts only what she may see', function () use ($priya, $P, $ids, $M, $t) { $h = page($priya, $P)['body']; return $ids($h) === [$M[1], $M[2], $M[4]] && (bool) preg_match('#id="ticket-peek-' . $t . '-more"[^>]*>\s*1 earlier message(?!s)#', $h); });

echo "== who may not\n";
chk('a ticket the caller may not see is 404 (Priya on someone else\'s ticket)', fn () => page($priya, '/tickets/peek.php?ticket=' . $W['t_jo'])['code'] === 404);
chk('…and its subject does not leak', fn () => !str_contains(page($priya, '/tickets/peek.php?ticket=' . $W['t_jo'])['body'], 'Printer on fire'));
chk('a collaborator of another queue: 404', fn () => page($colin, $P)['code'] === 404);
chk('an unknown ticket: 404', fn () => page($marco, '/tickets/peek.php?ticket=999999')['code'] === 404);
chk('no ticket named: 422', fn () => page($marco, '/tickets/peek.php')['code'] === 422);
chk('nobody signed in: JSON 401, a browser is sent away (302), never the ticket', function () use ($P) {
    $j = req('GET', $P, ['headers' => JSONH]); $h = req('GET', $P);
    return $j['code'] === 401 && $h['code'] === 302 && !str_contains($h['body'], 'SMOKE peek');
});

echo "== JSON\n";
[$c, $d] = screen($marco, $P);
chk('JSON: data.ticket has ticket_id, number, subject, status (the key), status_label, priority', fn () => $c === 200 && ($d['ticket']['ticket_id'] ?? null) === $t && ($d['ticket']['number'] ?? '') === $number && ($d['ticket']['subject'] ?? '') === $SUBJ
    && ($d['ticket']['status'] ?? '') === ticket_status($t) && ($d['ticket']['status_label'] ?? '') !== '' && ($d['ticket']['priority'] ?? '') === 'normal');
chk('JSON: data.messages are the last three {message_id, kind, author, excerpt, created_at}, oldest first', fn () => array_column($d['messages'] ?? [], 'message_id') === array_slice($M, -3) && array_column($d['messages'], 'kind') === ['public_reply', 'internal_note', 'public_reply']
    && ($d['messages'][1]['author'] ?? '') === 'SMOKE Marco' && ($d['messages'][1]['excerpt'] ?? '') === 'SECRETNOTE internal only' && (bool) preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) ($d['messages'][0]['created_at'] ?? '')));
chk('JSON: the excerpt is cut like the HTML one', fn () => ($d['messages'][2]['excerpt'] ?? '') === 'reply four ' . str_repeat('é', 188) . '…');
chk('JSON: total = 5 and earlier = 2 for staff', fn () => ($d['total'] ?? null) === 5 && ($d['earlier'] ?? null) === 2);
chk('JSON for the requester: total = 4, earlier = 1, no note', function () use ($priya, $P) { [$c, $d] = screen($priya, $P); return $c === 200 && ($d['total'] ?? null) === 4 && ($d['earlier'] ?? null) === 1 && !in_array('internal_note', array_column($d['messages'] ?? [], 'kind'), true) && !str_contains(json_encode($d), 'SECRETNOTE'); });

echo "== a peek is not a visit\n";
chk('peeking writes no activity row and marks no notification read', function () use ($marco, $priya, $P, $t) {
    q("INSERT INTO notifications (member_id, kind, ticket_id, title, body) VALUES (27, 'replied', :t, 'SMOKE unread', 'x')", ['t' => $t]);
    $a = last_activity_id();
    page($marco, $P); screen($marco, $P); page($priya, $P);
    return last_activity_id() === $a && (int) one('SELECT count(*) FROM notifications WHERE member_id = 27 AND ticket_id = :t AND read_at IS NULL', ['t' => $t]) >= 1;
});
chk('a ticket with no visible message says so without failing (200)', function () use ($marco, $W, $ids) { $r = page($marco, '/tickets/peek.php?ticket=' . $W['t_jo2']); return $r['code'] === 200 && $ids($r['body']) === [] && str_contains($r['body'], 'id="ticket-peek-' . $W['t_jo2'] . '"'); });

echo "== the inbox row\n";
$inbox = page($marco, '/inbox')['body'];
chk('the inbox still renders and lists the ticket', fn () => str_contains($inbox, 'id="ticket-row-' . $t . '"'));
chk('each row has the button #ticket-row-<id>-peek with hx-get to the peek of that ticket', fn () => (bool) preg_match('#<button[^>]*id="ticket-row-' . $t . '-peek"[^>]*>#', $inbox, $m) && str_contains($m[0], 'hx-get="/tickets/peek.php?ticket=' . $t . '"') && str_contains($m[0], 'type="button"'));
chk('…targeting the region #ticket-row-<id>-peek-region, which exists in the row', fn () => (bool) preg_match('#<button[^>]*id="ticket-row-' . $t . '-peek"[^>]*>#', $inbox, $m) && str_contains($m[0], 'hx-target="#ticket-row-' . $t . '-peek-region"') && str_contains($inbox, 'id="ticket-row-' . $t . '-peek-region"'));
chk('another row has its own button and region', fn () => str_contains($inbox, 'id="ticket-row-' . $W['t_jo'] . '-peek"') && str_contains($inbox, 'id="ticket-row-' . $W['t_jo'] . '-peek-region"'));
chk('the ticket page itself still opens', fn () => screen($marco, '/tickets/' . $t)[0] === 200);
finish();
