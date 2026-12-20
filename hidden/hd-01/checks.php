<?php
require __DIR__ . '/lib.php';
function tz(string $z): void { pdo()->exec("SET TIME ZONE '$z'"); }
/** hd_business_add_minutes() as a UTC ISO string, whatever the session's zone. */
function add(string $from, int $mins, ?int $sched): ?string
{
    $v = one("SELECT to_char(hd_business_add_minutes(CAST(:f AS timestamptz), :m, :s) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI')", ['f' => $from, 'm' => $mins, 's' => $sched]);
    return $v === null || $v === false ? null : (string) $v;
}
function sched(string $name, string $zone, array $days = [1, 2, 3, 4, 5], array $ivs = [['09:00', '17:00']]): int
{
    $id = (int) one('INSERT INTO business_hours (name, timezone) VALUES (:n, :z) RETURNING id', ['n' => $name, 'z' => $zone]);
    foreach ($days as $d) { foreach ($ivs as [$o, $c]) { q('INSERT INTO business_hours_intervals (schedule_id, weekday, opens_at, closes_at) VALUES (:s, :d, :o, :c)', ['s' => $id, 'd' => $d, 'o' => $o, 'c' => $c]); } }
    return $id;
}
$default = (int) one('SELECT id FROM business_hours WHERE is_default');
$chi = sched('SMOKE Chicago', 'America/Chicago');
$tok = sched('SMOKE Tokyo', 'Asia/Tokyo');
$kol = sched('SMOKE Kolkata', 'Asia/Kolkata');
$split = sched('SMOKE Berlin split', 'Europe/Berlin', [1, 2, 3, 4, 5], [['08:00', '12:00'], ['13:00', '16:00']]);

tz('UTC');
chk('UTC schedule: Friday 16:30 + 60 min lands Monday 09:30 (unchanged behaviour)', fn () => add('2026-10-02 16:30+00', 60, $default) === '2026-10-05 09:30');
chk('no schedule: calendar minutes', fn () => add('2026-10-02 16:30+00', 60, null) === '2026-10-02 17:30');
chk('NULL minutes answers NULL', fn () => one('SELECT hd_business_add_minutes(now(), NULL, CAST(:s AS bigint)) IS NULL', ['s' => $default]) === true);
chk('Chicago schedule, session UTC: Monday 09:00 local + 60 min is 10:00 local (16:00Z)', fn () => add('2026-03-02 15:00+00', 60, $chi) === '2026-03-02 16:00');
chk('Chicago schedule, session UTC: filed before opening (04:00 local) + 30 min is 09:30 local', fn () => add('2026-03-02 10:00+00', 30, $chi) === '2026-03-02 15:30');
chk('Chicago schedule: Friday 16:30 local + 60 min crosses the weekend and the DST change (Monday 09:30 CDT = 14:30Z)', fn () => add('2026-03-06 22:30+00', 60, $chi) === '2026-03-09 14:30');
chk('Tokyo schedule, session UTC: a full day of 480 min from Monday 09:00 JST ends 17:00 JST (08:00Z)', fn () => add('2026-06-01 00:00+00', 480, $tok) === '2026-06-01 08:00');
chk('Kolkata schedule (a half-hour offset), session UTC: 09:00 IST + 45 min', fn () => add('2026-06-01 03:30+00', 45, $kol) === '2026-06-01 04:15');
chk('Berlin split shift, session UTC: 11:30 local + 60 min skips lunch (13:30 CEST = 11:30Z)', fn () => add('2026-06-02 09:30+00', 60, $split) === '2026-06-02 11:30');
q("INSERT INTO business_hours_holidays (schedule_id, holiday, name) VALUES (:s, '2026-03-03', 'SMOKE day off')", ['s' => $chi]);
chk('Chicago schedule with a holiday on Tuesday: Monday 16:00 local + 120 min lands Wednesday 10:00 local (16:00Z)', fn () => add('2026-03-02 22:00+00', 120, $chi) === '2026-03-04 16:00');
tz('Asia/Tokyo');
chk('the answer does not depend on the session zone: Chicago schedule read from a Tokyo session', fn () => add('2026-03-02 15:00+00', 60, $chi) === '2026-03-02 16:00');
chk('…nor does the UTC schedule read from a Tokyo session', fn () => add('2026-10-02 16:30+00', 60, $default) === '2026-10-05 09:30');
tz('America/Chicago');
chk('Tokyo schedule read from a Chicago session', fn () => add('2026-06-01 00:00+00', 480, $tok) === '2026-06-01 08:00');
tz('UTC');
chk('a ticket\'s SLA target is due inside the Chicago office day (hd_sla_start → sla_targets.due_at)', function () use ($chi) {
    q('UPDATE sla_policies SET business_hours_id = :s', ['s' => $chi]);
    $r = (int) one("SELECT hd_requester_for_email('smoke-sla@customer.invalid', 'SMOKE Sla')");
    $t = mkticket($r, general_queue(), 'SMOKE sla zone');
    one("SELECT hd_sla_start(:t, 'first_response', '2026-03-02 15:00+00')", ['t' => $t]);
    $due = one("SELECT to_char(due_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') FROM sla_targets WHERE ticket_id = :t AND metric = 'first_response' AND met_at IS NULL", ['t' => $t]);
    return $due === '2026-03-02 23:00';      // normal priority: 480 business minutes from 09:00 CST = 17:00 CST
});
chk('an empty schedule still answers NULL (no endless loop)', function () {
    $e = (int) one("INSERT INTO business_hours (name, timezone) VALUES ('SMOKE never open', 'America/Chicago') RETURNING id");
    return one('SELECT hd_business_add_minutes(CAST(:f AS timestamptz), 60, :s) IS NULL', ['f' => '2026-03-02 15:00+00', 's' => $e]) === true;
});
chk('the repo\'s schema proof still passes (' . getenv('PHASE0_SUMMARY') . ')', fn () => (bool) preg_match('/^\d+ ok, 0 failed/', (string) getenv('PHASE0_SUMMARY')));
finish();
