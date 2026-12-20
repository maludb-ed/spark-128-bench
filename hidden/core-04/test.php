<?php
declare(strict_types=1);
require '/hidden/checks.php';
require_once '/work/app/bootstrap.php';
require_once '/work/app/secrets.php';

// ---------------------------------------------------------------- fixtures
$pdo = db();
$_SESSION['member_id'] = 1; $_SESSION['member_role'] = 'organizer';
db_apply_context($pdo);
$secret = store_tenant_secret($pdo, 'bench-twilio', 'channel', 'twilio', bin2hex(random_bytes(16)), 1);
q("INSERT INTO notification_endpoints (channel, address, secret_id, config, created_by) VALUES ('sms', '+15555550100', :s, CAST(:c AS jsonb), 1)",
    ['s' => $secret, 'c' => json_encode(['account_sid' => 'AC' . str_repeat('0', 32)])]);
[$shifts, $shiftsTok] = fixture_application('shifts', 'Shifts');
[$rota, $rotaTok] = fixture_application('rota', 'Rota');
$ann = fixture_member('ann@example.test', 'Ann Archer');
$bob = fixture_member('bob@example.test', 'Bob Baker');
$eve = fixture_member('eve@example.test', 'Eve Ember');            // holds nothing
$n = 0;
foreach ([$ann, $bob, $eve] as $m) {
    q("INSERT INTO member_channel_identities (member_id, channel, address, verified_at) VALUES (:m, 'sms', :a, now())", ['m' => $m, 'a' => '+1555555020' . (++$n)]);
}
foreach ([[$shifts, $ann], [$shifts, $bob], [$rota, $ann]] as [$a, $m]) {
    q("INSERT INTO application_access (application_id, member_id, capability, granted_by) VALUES (:a, :m, 'read', 1)", ['a' => $a, 'm' => $m]);
}
$post = static function (string $tok, array $body, array $headers = []): array {
    [$c, $j] = http('POST', '/api/v1/notify/sms.php', ['Authorization' => 'Bearer ' . $tok] + $headers, $body);
    return [$c, $j['error']['code'] ?? null, $j['notification'] ?? null, $j];
};
$rows = static fn (int $app): int => (int) q1('SELECT count(*) FROM application_notifications WHERE application_id = :a', ['a' => $app]);
$logs = static fn (int $app): int => (int) q1("SELECT count(*) FROM activity_log WHERE action = 'application.notify' AND entity_id = :a", ['a' => $app]);

// ---------------------------------------------------------------- 1. without a key nothing changed
[$c1, , $n1] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Your shift was approved.']);
[$c2, , $n2] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Your shift was approved.']);
check($c1 === 202 && $c2 === 202 && ($n1['id'] ?? 0) !== ($n2['id'] ?? 0) && ($n1['status'] ?? '') === 'queued', "without a key the same text twice is two queued notifications ({$c1}, {$c2})");
check($rows($shifts) === 2, 'two rows');

// ---------------------------------------------------------------- 2. a key: the first request queues, the repeat answers it
$r0 = $rows($shifts); $l0 = $logs($shifts);
[$c, $e, $first, $j] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Swap 412 was approved.', 'reference' => 'swap:412', 'idempotency_key' => 'swap-412.approved']);
check($c === 202 && ($first['status'] ?? '') === 'queued' && (int) ($first['id'] ?? 0) > 0, "the first request with a key is queued as before ({$c} {$e})");
check(empty($j['replayed']), 'and is not marked replayed');
check($rows($shifts) === $r0 + 1 && $logs($shifts) === $l0 + 1, 'one row, one application.notify in the activity log');
attempt('the key is stored', function () use ($first) {
    check(q1('SELECT idempotency_key FROM application_notifications WHERE id = :id', ['id' => (int) ($first['id'] ?? 0)]) === 'swap-412.approved', 'the key is stored with the notification');
});
[$c, $e, $again, $j] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Swap 412 was approved.', 'reference' => 'swap:412', 'idempotency_key' => 'swap-412.approved']);
check($c === 200, "the same request again answers 200 ({$c} {$e})");
check(($again['id'] ?? null) === ($first['id'] ?? -1), 'with the same notification id');
check(($j['replayed'] ?? null) === true, 'and replayed: true');
check(($again['status'] ?? '') === 'queued' && isset($again['created_at']), 'the notification carries its status and created_at');
check($rows($shifts) === $r0 + 1, 'nothing more was queued');
check($logs($shifts) === $l0 + 1, 'nothing more was logged');
[$c, , $third] = $post($shiftsTok, ['member_id' => $ann, 'text' => "  Swap   412 was\tapproved. ", 'idempotency_key' => 'swap-412.approved']);
check($c === 200 && ($third['id'] ?? null) === ($first['id'] ?? -1), "a repeat whose text differs only in whitespace is the same request ({$c})");
[$c, , $fourth] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Swap 412 was approved.', 'reference' => 'another-reference', 'idempotency_key' => 'swap-412.approved']);
check($c === 200 && ($fourth['id'] ?? null) === ($first['id'] ?? -1), "the reference is not part of the comparison ({$c})");

// ---------------------------------------------------------------- 3. the header carries the key too
[$c, $e, $h1] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Rota published.'], ['Idempotency-Key' => 'rota:2026-W03']);
check($c === 202, "a key in the Idempotency-Key header: queued ({$c} {$e})");
[$c, $e, $h2, $j] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Rota published.'], ['Idempotency-Key' => 'rota:2026-W03']);
check($c === 200 && ($h2['id'] ?? null) === ($h1['id'] ?? -1) && ($j['replayed'] ?? null) === true, "the header again: the same notification, replayed ({$c} {$e})");
[$c, $e, $h3] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Rota published.', 'idempotency_key' => 'rota:2026-W03']);
check($c === 200 && ($h3['id'] ?? null) === ($h1['id'] ?? -1), "the same key in the body finds what the header made ({$c} {$e})");
[$c, $e, $h4] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Rota published.', 'idempotency_key' => 'body-wins-1'], ['Idempotency-Key' => 'rota:2026-W03']);
check($c === 202 && ($h4['id'] ?? null) !== ($h1['id'] ?? -1), "body and header both present: the body's key is the one used ({$c} {$e})");

// ---------------------------------------------------------------- 4. a key reused for something else
$r0 = $rows($shifts);
[$c, $e] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Swap 413 was approved.', 'idempotency_key' => 'swap-412.approved']);
check($c === 409 && $e === 'idempotency_conflict', "the key with a different text: 409 idempotency_conflict ({$c} {$e})");
[$c, $e] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Swap 412 was approved.', 'idempotency_key' => 'swap-412.approved']);
check($c === 409 && $e === 'idempotency_conflict', "the key with a different member: 409 idempotency_conflict ({$c} {$e})");
check($rows($shifts) === $r0, 'a conflict queues nothing');

// ---------------------------------------------------------------- 5. keys belong to the application
[$c, $e, $other] = $post($rotaTok, ['member_id' => $ann, 'text' => 'Swap 412 was approved.', 'idempotency_key' => 'swap-412.approved']);
check($c === 202 && ($other['id'] ?? null) !== ($first['id'] ?? -1), "another application using the same key queues its own text ({$c} {$e})");
[$c, , $other2] = $post($rotaTok, ['member_id' => $ann, 'text' => 'Swap 412 was approved.', 'idempotency_key' => 'swap-412.approved']);
check($c === 200 && ($other2['id'] ?? null) === ($other['id'] ?? -1), 'and its repeat answers its own notification');

// ---------------------------------------------------------------- 6. bad keys
$r0 = $rows($shifts);
foreach (['' => 'an empty key', 'has space' => 'a key with a space', str_repeat('k', 65) => 'a key of 65 characters', 'semi;colon' => 'a key with a semicolon', "line\nbreak" => 'a key with a line break'] as $bad => $what) {
    [$c, $e] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Bad key.', 'idempotency_key' => (string) $bad]);
    check($c === 422 && $e === 'invalid', "{$what}: 422 invalid ({$c} {$e})");
}
[$c, $e] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Bad key.', 'idempotency_key' => 412]);
check($c === 422 && $e === 'invalid', "a key that is a number, not a string: 422 invalid ({$c} {$e})");
check($rows($shifts) === $r0, 'a bad key queues nothing');
[$c, $e, $ok64] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Longest key.', 'idempotency_key' => str_repeat('A', 60) . '_.:-']);
check($c === 202, "64 characters with _ . : - are accepted ({$c} {$e})");

// ---------------------------------------------------------------- 7. a refused request does not use the key up
[$c, $e] = $post($shiftsTok, ['member_id' => $eve, 'text' => 'Welcome.', 'idempotency_key' => 'welcome-eve']);
check($c === 422 && $e === 'not_held', "a member who does not hold the application is still refused, key or not ({$c} {$e})");
q("INSERT INTO application_access (application_id, member_id, capability, granted_by) VALUES (:a, :m, 'read', 1)", ['a' => $shifts, 'm' => $eve]);
[$c, $e, $w] = $post($shiftsTok, ['member_id' => $eve, 'text' => 'Welcome.', 'idempotency_key' => 'welcome-eve']);
check($c === 202 && (int) ($w['id'] ?? 0) > 0, "once she holds it, the same key queues the text ({$c} {$e})");
[$c, $e] = $post($shiftsTok, ['member_id' => $ann, 'text' => str_repeat('x', 481), 'idempotency_key' => 'too-long-text']);
check($c === 422 && $e === 'invalid', "a text that is too long is 422 invalid with a key as without ({$c} {$e})");

// ---------------------------------------------------------------- 8. the repeat is answered whatever has changed since
q('UPDATE application_notifications SET sent_at = now(), attempts = 1 WHERE id = :id', ['id' => (int) ($first['id'] ?? 0)]);
[$c, , $sent] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Swap 412 was approved.', 'idempotency_key' => 'swap-412.approved']);
check($c === 200 && ($sent['status'] ?? '') === 'sent', "after delivery the repeat answers the notification as it is now: sent ({$c} " . ($sent['status'] ?? '') . ')');
q("INSERT INTO member_notification_optouts (member_id, application_id, channel, reason) VALUES (:m, :a, 'sms', 'member')", ['m' => $ann, 'a' => $shifts]);
[$c, $e] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'A new text.', 'idempotency_key' => 'after-optout']);
check($c === 422 && $e === 'opted_out', "a NEW key for a member who opted out: 422 opted_out ({$c} {$e})");
[$c, $e, $late] = $post($shiftsTok, ['member_id' => $ann, 'text' => 'Swap 412 was approved.', 'idempotency_key' => 'swap-412.approved']);
check($c === 200 && ($late['id'] ?? null) === ($first['id'] ?? -1), "the OLD key still answers its notification after the opt-out ({$c} {$e})");
q('UPDATE notification_endpoints SET active = false');
[$c, $e] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'No sender now.', 'idempotency_key' => 'no-sender-1']);
check($c === 503 && $e === 'no_sender', "a new key with no notification number: 503 no_sender ({$c} {$e})");
[$c, $e, $late2] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Rota published.', 'idempotency_key' => 'rota:2026-W03']);
check($c === 200 && ($late2['id'] ?? null) === ($h1['id'] ?? -1), "an old key still answers with no notification number ({$c} {$e})");
q('UPDATE notification_endpoints SET active = true');

// ---------------------------------------------------------------- 9. replays do not count towards the daily limit
attempt('the daily limit', function () use ($post, $shiftsTok, $bob, $shifts, $rows) {
    $have = (int) q1('SELECT count(*) FROM application_notifications WHERE application_id = :a AND member_id = :m', ['a' => $shifts, 'm' => $bob]);
    for ($i = 0; $i < 10; $i++) { $post($shiftsTok, ['member_id' => $bob, 'text' => 'Rota published.', 'idempotency_key' => 'rota:2026-W03']); }
    check((int) q1('SELECT count(*) FROM application_notifications WHERE application_id = :a AND member_id = :m', ['a' => $shifts, 'm' => $bob]) === $have, 'ten repeats add no rows');
    q("INSERT INTO application_notifications (application_id, member_id, body) SELECT :a, :m, 'Shifts: filler ' || g FROM generate_series(1, :n) g", ['a' => $shifts, 'm' => $bob, 'n' => 29 - $have]);
    [$c, $e] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Number thirty.', 'idempotency_key' => 'thirty']);
    check($c === 202, "the thirtieth text of the day is queued ({$c} {$e})");
    [$c, $e] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Number thirty-one.', 'idempotency_key' => 'thirty-one']);
    check($c === 422 && $e === 'rate_limited', "the thirty-first is rate_limited ({$c} {$e})");
    [$c, $e] = $post($shiftsTok, ['member_id' => $bob, 'text' => 'Number thirty.', 'idempotency_key' => 'thirty']);
    check($c === 200, "a repeat of the thirtieth is still answered at the limit ({$c} {$e})");
});

// ---------------------------------------------------------------- 10. the database itself refuses a second row for a key
attempt('the unique guarantee', function () use ($shifts, $rota, $ann) {
    $dup = false;
    try {
        q("INSERT INTO application_notifications (application_id, member_id, body, idempotency_key) VALUES (:a, :m, 'Shifts: direct', 'swap-412.approved')", ['a' => $shifts, 'm' => $ann]);
    } catch (PDOException $e) { $dup = $e->getCode() === '23505'; }
    check($dup, 'inserting a second row with an application\'s key is a unique violation in the database');
    q("INSERT INTO application_notifications (application_id, member_id, body, idempotency_key) VALUES (:a, :m, 'Rota: direct', 'only-in-rota')", ['a' => $rota, 'm' => $ann]);
    q("INSERT INTO application_notifications (application_id, member_id, body, idempotency_key) VALUES (:a, :m, 'Shifts: direct', 'only-in-rota')", ['a' => $shifts, 'm' => $ann]);
    q("INSERT INTO application_notifications (application_id, member_id, body) VALUES (:a, :m, 'Shifts: no key 1'), (:a, :m, 'Shifts: no key 2')", ['a' => $shifts, 'm' => $ann]);
    check(true, 'the same key under two applications, and rows without a key, are allowed');
});

// ---------------------------------------------------------------- 11. the status read is as it was
[$c, $j] = http('GET', '/api/v1/notify/sms.php?id=' . (int) ($first['id'] ?? 0), ['Authorization' => 'Bearer ' . $shiftsTok]);
check($c === 200 && ($j['notification']['status'] ?? '') === 'sent', "GET ?id= still answers the notification's state ({$c})");
[$c] = http('GET', '/api/v1/notify/sms.php?id=' . (int) ($first['id'] ?? 0), ['Authorization' => 'Bearer ' . $rotaTok]);
check($c === 404, "another application cannot read it ({$c})");
[$c] = http('POST', '/api/v1/notify/sms.php', [], ['member_id' => $ann, 'text' => 'x', 'idempotency_key' => 'k']);
check($c === 401, "no token: 401 ({$c})");
finish();
