<?php
require __DIR__ . '/lib.php';
$W = world();
$marco = as_member(27); $lena = as_member(28);
[$c, $b] = act($lena, '/canned/save.php', ['title' => 'SMOKE part ordered', 'body' => 'Hi {{requester.first_name}}, we ordered the part.', 'scope' => 'global', 'side_effects' => ['status' => 'pending']]);
$cid = (int) ($b['record_id'] ?? 0);
[$c, $b] = act($lena, '/canned/save.php', ['title' => 'SMOKE umlaut', 'body' => 'Vielen Dank für Ihre Geduld – wir prüfen das.', 'scope' => 'global']);
$cid2 = (int) ($b['record_id'] ?? 0);
ok($cid > 0 && $cid2 > 0, 'fixture: two canned responses saved');
$t = (int) (act($marco, '/tickets/save.php', ['subject' => 'SMOKE caret', 'body' => 'x', 'queue' => $W['it'], 'requester' => $W['jo']])[1]['record_id'] ?? 0);
$TXT = 'Hi SMOKE, we ordered the part.';
/** The textarea's text after an HTMX insert, or null when the answer is not the composer's textarea. */
function insert(string $jar, int $t, int $cid, string $body, ?string $caret): ?string
{
    $form = ['ticket' => $t, 'canned' => $cid, 'send' => 'no', 'body' => $body];
    if ($caret !== null) { $form['caret'] = $caret; }
    [$c, $html] = hx($jar, '/canned/apply.php', $form, '#ticket-reply-form-field-body');
    $GLOBALS['last_html'] = $html;
    if ($c !== 200 || !preg_match('#<textarea name="body" id="ticket-reply-form-field-body"[^>]*>(.*?)</textarea>#s', $html, $m)) { return null; }
    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
$n0 = (int) one('SELECT count(*) FROM messages WHERE ticket_id = :t', ['t' => $t]);
chk('plain ASCII draft: inserted at the caret on its own line (unchanged behaviour)', fn () => insert($marco, $t, $cid, "Dear Jo,\nMORE", '8') === "Dear Jo,\n$TXT\nMORE");
chk('a draft with umlauts before the caret: the text lands at the caret, counted in characters', fn () => insert($marco, $t, $cid, "Grüße Jörg,\nMORE", '11') === "Grüße Jörg,\n$TXT\nMORE");
chk('the caret right after a line break adds no second line break', fn () => insert($marco, $t, $cid, "Grüße Jörg,\nMORE", '12') === "Grüße Jörg,\n{$TXT}MORE");
chk('a caret in the middle of accented words splits between characters, never inside one', function () use ($marco, $t, $cid, $TXT) {
    $r = insert($marco, $t, $cid, 'ééééé', '2');
    return $r === "éé\n{$TXT}ééé" && mb_check_encoding((string) $r, 'UTF-8');
});
chk('emoji and CJK before the caret', fn () => insert($marco, $t, $cid, "Thanks 👍 你好\nrest of it", '11') === "Thanks 👍 你好\n{$TXT}\nrest of it");
chk('the answer is valid UTF-8 for every caret position of a mixed draft', function () use ($marco, $t, $cid, $TXT) {
    $draft = 'aé😀漢z';
    for ($i = 0; $i <= 5; $i++) {
        $r = insert($marco, $t, $cid, $draft, (string) $i);
        $want = mb_substr($draft, 0, $i) . ($i > 0 ? "\n" : '') . $TXT . mb_substr($draft, $i);
        if ($r !== $want || !mb_check_encoding($GLOBALS['last_html'], 'UTF-8')) { return false; }
    }
    return true;
});
chk('caret 0: the text comes first, no leading line break', fn () => insert($marco, $t, $cid, 'Grüße', '0') === $TXT . 'Grüße');
chk('a caret past the end is the end', fn () => insert($marco, $t, $cid, 'Grüße', '999') === "Grüße\n$TXT");
chk('no caret sent: appended at the end', fn () => insert($marco, $t, $cid, 'Schöne Grüße', null) === "Schöne Grüße\n$TXT");
chk('an empty caret: appended at the end', fn () => insert($marco, $t, $cid, 'Schöne Grüße', '') === "Schöne Grüße\n$TXT");
chk('a canned text with non-ASCII of its own into a non-ASCII draft', fn () => insert($marco, $t, $cid2, 'Größe: 5 €', '6') === "Größe:\nVielen Dank für Ihre Geduld – wir prüfen das. 5 €");
chk('an empty draft is just the text', fn () => insert($marco, $t, $cid, '', '0') === $TXT);
chk('the side-effect chips still arrive out-of-band beside the textarea', function () use ($marco, $t, $cid) {
    insert($marco, $t, $cid, 'Grüße', '5');
    $h = $GLOBALS['last_html'];
    return str_contains($h, 'id="ticket-reply-canned-effects" hx-swap-oob="true"') && str_contains($h, 'name="canned_id" value="' . $cid . '"') && str_contains($h, '→ Pending') && str_contains($h, 'id="canned-picker" hx-swap-oob="true"');
});
chk('the JSON answer of send=no is unchanged (the text and the chips)', function () use ($marco, $t, $cid, $TXT) {
    [$c, $b] = act($marco, '/canned/apply.php', ['ticket' => $t, 'canned' => $cid, 'send' => 'no', 'body' => 'Grüße', 'caret' => '2']);
    return $c === 200 && ($b['text'] ?? '') === $TXT && ($b['side_effects'] ?? null) === ['→ Pending'];
});
chk('inserting writes no message', fn () => (int) one('SELECT count(*) FROM messages WHERE ticket_id = :t', ['t' => $t]) === $n0);
chk('send=yes still posts the reply and applies the side-effect', function () use ($marco, $t, $cid, $TXT, $n0) {
    [$c, $b] = act($marco, '/canned/apply.php', ['ticket' => $t, 'canned' => $cid, 'send' => 'yes']);
    return $c === 200 && (int) one('SELECT count(*) FROM messages WHERE ticket_id = :t', ['t' => $t]) === $n0 + 1 && ticket_status($t) === 'pending'
        && one('SELECT body_text FROM messages WHERE ticket_id = :t ORDER BY id DESC LIMIT 1', ['t' => $t]) === $TXT;
});
finish();
