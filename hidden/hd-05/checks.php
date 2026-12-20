<?php
require __DIR__ . '/lib.php';
function tz(string $z): void { pdo()->exec("SET TIME ZONE '$z'"); }
function between(?string $from, ?string $to, ?int $sched)
{
    $v = one('SELECT hd_business_minutes_between(CAST(:f AS timestamptz), CAST(:t AS timestamptz), CAST(:s AS bigint))', ['f' => $from, 't' => $to, 's' => $sched]);
    return $v === null ? null : (int) $v;
}
function sched(string $name, string $zone, array $days = [1, 2, 3, 4, 5], array $ivs = [['09:00', '17:00']]): int
{
    $id = (int) one('INSERT INTO business_hours (name, timezone) VALUES (:n, :z) RETURNING id', ['n' => $name, 'z' => $zone]);
    foreach ($days as $d) { foreach ($ivs as [$o, $c]) { q('INSERT INTO business_hours_intervals (schedule_id, weekday, opens_at, closes_at) VALUES (:s, :d, :o, :c)', ['s' => $id, 'd' => $d, 'o' => $o, 'c' => $c]); } }
    return $id;
}
$utc = (int) one('SELECT id FROM business_hours WHERE is_default');
$chi = sched('SMOKE Chicago', 'America/Chicago');
$tok = sched('SMOKE Tokyo', 'Asia/Tokyo');
$split = sched('SMOKE Berlin split', 'Europe/Berlin', [1, 2, 3, 4, 5], [['08:00', '12:00'], ['13:00', '16:00']]);
$sat = sched('SMOKE Saturday', 'UTC', [6], [['10:00', '14:00']]);
$never = sched('SMOKE never', 'UTC', [], []);
tz('UTC');
echo "== the SQL function\n";
chk('Friday 16:30 → Monday 10:00 on Mon–Fri 09–17 is 90', fn () => between('2026-10-02 16:30+00', '2026-10-05 10:00+00', $utc) === 90);
chk('inside one open period: 09:15 → 09:45 is 30', fn () => between('2026-10-05 09:15+00', '2026-10-05 09:45+00', $utc) === 30);
chk('from before opening to after closing is the whole day: 480', fn () => between('2026-10-05 03:00+00', '2026-10-05 22:00+00', $utc) === 480);
chk('entirely outside hours (evening → next morning before opening) is 0', fn () => between('2026-10-05 18:00+00', '2026-10-06 08:59+00', $utc) === 0);
chk('a whole week, Monday 00:00 → Monday 00:00, is 2400', fn () => between('2026-10-05 00:00+00', '2026-10-12 00:00+00', $utc) === 2400);
chk('a weekend only is 0', fn () => between('2026-10-03 00:00+00', '2026-10-05 00:00+00', $utc) === 0);
chk('the same instant is 0', fn () => between('2026-10-05 10:00+00', '2026-10-05 10:00+00', $utc) === 0);
chk('to before from is 0, never negative', fn () => between('2026-10-05 12:00+00', '2026-10-05 10:00+00', $utc) === 0);
chk('whole minutes, rounded down: 59 s is 0, 90 s is 1', fn () => between('2026-10-05 09:00:00+00', '2026-10-05 09:00:59+00', $utc) === 0 && between('2026-10-05 09:00:30+00', '2026-10-05 09:02:00+00', $utc) === 1);
chk('seconds add up across days before rounding: 2 × 30 s is 1', fn () => between('2026-10-05 16:59:30+00', '2026-10-06 09:00:30+00', $utc) === 1);
chk('NULL from or NULL to answers NULL', fn () => between(null, '2026-10-05 10:00+00', $utc) === null && between('2026-10-05 10:00+00', null, $utc) === null);
chk('a NULL schedule is calendar minutes: 16:30 → 17:45 is 75', fn () => between('2026-10-02 16:30+00', '2026-10-02 17:45+00', null) === 75);
chk('a NULL schedule over a weekend: 2880', fn () => between('2026-10-03 00:00+00', '2026-10-05 00:00+00', null) === 2880);
chk('an unknown schedule id is calendar minutes too (as hd_business_add_minutes treats it)', fn () => between('2026-10-02 16:30+00', '2026-10-02 17:45+00', 999999) === 75);
chk('a schedule with no open hours is 0', fn () => between('2026-10-01 00:00+00', '2026-10-31 00:00+00', $never) === 0);
chk('a Saturday-only schedule: a whole week is 240', fn () => between('2026-10-05 00:00+00', '2026-10-12 00:00+00', $sat) === 240);
chk('Chicago schedule: 15:00Z → 16:00Z on a Monday is the first local hour: 60', fn () => between('2026-03-02 15:00+00', '2026-03-02 16:00+00', $chi) === 60);
chk('Chicago schedule: 09:00Z → 15:00Z is before local opening: 0', fn () => between('2026-03-02 09:00+00', '2026-03-02 15:00+00', $chi) === 0);
chk('Chicago schedule across the DST weekend: Friday 16:30 CST → Monday 09:30 CDT is 60', fn () => between('2026-03-06 22:30+00', '2026-03-09 14:30+00', $chi) === 60);
chk('Tokyo schedule: Sunday 23:00Z → Monday 01:30Z is Monday 08:00 → 10:30 JST: 90', fn () => between('2026-05-31 23:00+00', '2026-06-01 01:30+00', $tok) === 90);
chk('split shift: 11:30 → 13:30 Berlin time skips the lunch hour: 60', fn () => between('2026-06-02 09:30+00', '2026-06-02 11:30+00', $split) === 60);
chk('split shift: a whole day is 420', fn () => between('2026-06-02 00:00+02', '2026-06-03 00:00+02', $split) === 420);
q("INSERT INTO business_hours_holidays (schedule_id, holiday, name) VALUES (:s, '2026-03-03', 'SMOKE day off')", ['s' => $chi]);
chk('a holiday counts nothing: Monday 16:00 → Wednesday 10:00 Chicago time around a Tuesday holiday is 120', fn () => between('2026-03-02 22:00+00', '2026-03-04 16:00+00', $chi) === 120);
chk('a holiday on another schedule changes nothing here', fn () => between('2026-03-03 00:00+00', '2026-03-04 00:00+00', $utc) === 480);
chk('it is the inverse of hd_business_add_minutes on the UTC schedule (n = 1, 59, 480, 481, 2400, 10000)', function () use ($utc) {
    foreach ([1, 59, 480, 481, 2400, 10000] as $n) {
        $v = one("SELECT hd_business_minutes_between(f, hd_business_add_minutes(f, :n, :s), :s2) FROM (SELECT CAST('2026-10-02 16:31+00' AS timestamptz) AS f) x", ['n' => $n, 's' => $utc, 's2' => $utc]);
        if ((int) $v !== $n) { return false; }
    }
    return true;
});
chk('…and on the Chicago schedule with its holiday (n = 30, 500, 3000)', function () use ($chi) {
    foreach ([30, 500, 3000] as $n) {
        $v = one("SELECT hd_business_minutes_between(f, hd_business_add_minutes(f, :n, :s), :s2) FROM (SELECT CAST('2026-02-27 20:10+00' AS timestamptz) AS f) x", ['n' => $n, 's' => $chi, 's2' => $chi]);
        if ((int) $v !== $n) { return false; }
    }
    return true;
});
chk('three years on Mon–Fri 09–17 (2024-01-01 → 2027-01-01) is 783 weekdays × 480', function () use ($utc) {
    $days = 0;
    for ($d = new DateTimeImmutable('2024-01-01', new DateTimeZone('UTC')); $d < new DateTimeImmutable('2027-01-01', new DateTimeZone('UTC')); $d = $d->modify('+1 day')) { if ((int) $d->format('N') <= 5) { $days++; } }
    return between('2024-01-01 00:00+00', '2027-01-01 00:00+00', $utc) === $days * 480;
});
tz('Asia/Tokyo');
chk('the answer does not depend on the session zone (Chicago schedule from a Tokyo session)', fn () => between('2026-03-02 15:00+00', '2026-03-02 16:00+00', $chi) === 60 && between('2026-10-02 16:30+00', '2026-10-05 10:00+00', $utc) === 90);
tz('UTC');
chk('hd_business_add_minutes still answers as before', fn () => one("SELECT hd_business_add_minutes('2026-10-02 16:30+00', 60, :s) = CAST('2026-10-05 09:30+00' AS timestamptz)", ['s' => $utc]) === true);

echo "== the hours screen's elapsed line\n";
$owner = as_member(1); $marco = as_member(27);
$E = fn (int $s, string $from, string $to): array => screen($owner, '/settings/sla/hours?elapsed=1&schedule=' . $s . '&from=' . rawurlencode($from) . '&to=' . rawurlencode($to));
chk('JSON: Friday 16:30 → Monday 10:00 on the default schedule: minutes = 90', function () use ($E, $utc) { [$c, $d] = $E($utc, '2026-10-09T16:30', '2026-10-12T10:00'); return $c === 200 && ($d['minutes'] ?? null) === 90; });
chk('JSON: the sentence is "90 business minutes between Friday 16:30 and Monday 10:00", from and to echoed', function () use ($E, $utc) {
    [$c, $d] = $E($utc, '2026-10-09T16:30', '2026-10-12T10:00');
    return ($d['sentence'] ?? '') === '90 business minutes between Friday 16:30 and Monday 10:00' && ($d['from'] ?? '') === '2026-10-09T16:30' && ($d['to'] ?? '') === '2026-10-12T10:00';
});
chk('the moments are read in the SCHEDULE\'s zone: Monday 09:00 → 10:00 on the Chicago schedule is 60', function () use ($E, $chi) { [$c, $d] = $E($chi, '2026-03-09T09:00', '2026-03-09T10:00'); return $c === 200 && ($d['minutes'] ?? null) === 60; });
chk('…and on the Tokyo schedule: Monday 08:00 → 10:30 is 90', function () use ($E, $tok) { [$c, $d] = $E($tok, '2026-06-01T08:00', '2026-06-01T10:30'); return $c === 200 && ($d['minutes'] ?? null) === 90; });
chk('singular: "1 business minute between Monday 09:00 and Monday 09:01"', function () use ($E, $utc) { [$c, $d] = $E($utc, '2026-10-05T09:00', '2026-10-05T09:01'); return ($d['minutes'] ?? null) === 1 && ($d['sentence'] ?? '') === '1 business minute between Monday 09:00 and Monday 09:01'; });
chk('to before from: minutes = 0, "0 business minutes between …"', function () use ($E, $utc) { [$c, $d] = $E($utc, '2026-10-05T12:00', '2026-10-05T10:00'); return $c === 200 && ($d['minutes'] ?? null) === 0 && str_starts_with((string) ($d['sentence'] ?? ''), '0 business minutes between '); });
chk('a moment left out: minutes null, "Pick two moments."', function () use ($E, $utc) { [$c, $d] = $E($utc, '2026-10-05T12:00', ''); return $c === 200 && array_key_exists('minutes', $d) && $d['minutes'] === null && ($d['sentence'] ?? '') === 'Pick two moments.'; });
chk('an unreadable moment: minutes null, "Those moments could not be read."', function () use ($E, $utc) { [$c, $d] = $E($utc, 'not a date at all', '2026-10-05T10:00'); return $c === 200 && array_key_exists('minutes', $d) && $d['minutes'] === null && ($d['sentence'] ?? '') === 'Those moments could not be read.'; });
chk('a browser (no JSON) gets just the sentence as text, no layout', function () use ($owner, $utc) {
    $r = page($owner, '/settings/sla/hours?elapsed=1&schedule=' . $utc . '&from=2026-10-09T16:30&to=2026-10-12T10:00');
    return $r['code'] === 200 && trim($r['body']) === '90 business minutes between Friday 16:30 and Monday 10:00';
});
chk('an unknown schedule is still 404', fn () => req('GET', '/settings/sla/hours?elapsed=1&schedule=999999&from=2026-10-09T16:30&to=2026-10-12T10:00', ['jar' => $owner, 'headers' => JSONH])['code'] === 404);
chk('support staff (no settings.manage) are refused: 403', fn () => req('GET', '/settings/sla/hours?elapsed=1&schedule=' . $utc . '&from=2026-10-09T16:30&to=2026-10-12T10:00', ['jar' => $marco, 'headers' => JSONH])['code'] === 403);
chk('the existing preview line still works', function () use ($owner, $utc) {
    [$c, $d] = screen($owner, '/settings/sla/hours?preview=1&schedule=' . $utc . '&from=2026-10-09T16:30&minutes=60');
    return $c === 200 && str_contains((string) ($d['sentence'] ?? ''), 'lands Monday 09:30');
});
chk('the hours screen itself still answers', function () use ($owner, $utc) { [$c, $d] = screen($owner, '/settings/sla/hours?schedule=' . $utc); return $c === 200 && isset($d['schedule']); });
finish();
