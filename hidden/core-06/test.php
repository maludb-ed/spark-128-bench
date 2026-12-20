<?php
declare(strict_types=1);
require '/hidden/checks.php';

[$appId, $tok] = fixture_application('helpdesk', 'Help Desk');
$auth = ['Authorization' => 'Bearer ' . $tok];
$tz = static function (string $name): void { q('UPDATE business_settings SET timezone = :t', ['t' => $name]); };
/** Set the week: [weekday => [is_open, opens, closes]]; days not named are closed 09:00–17:00. */
$week = static function (array $days): void {
    for ($d = 1; $d <= 7; $d++) {
        [$open, $a, $b] = $days[$d] ?? [false, '09:00', '17:00'];
        q('UPDATE business_hours SET is_open = :o, opens = :a, closes = :b WHERE weekday = :d', ['o' => $open ? 't' : 'f', 'a' => $a, 'b' => $b, 'd' => $d]);
    }
};
$monFri = [1 => [true, '09:00', '17:00'], 2 => [true, '09:00', '17:00'], 3 => [true, '09:00', '17:00'], 4 => [true, '09:00', '17:00'], 5 => [true, '09:00', '17:00']];
$ask = static function (?string $at) use ($auth): array {
    [$c, $j] = http('GET', '/api/v1/business/hours.php' . ($at !== null ? '?at=' . rawurlencode($at) : ''), $auth);
    return [$c, $j, $j['error']['code'] ?? null];
};
/** One expectation: at → open, next_change. */
$expect = static function (string $label, string $at, bool $open, ?string $next) use ($ask): void {
    [$c, $j] = $ask($at);
    check($c === 200 && ($j['open'] ?? null) === $open && array_key_exists('next_change', $j) && $j['next_change'] === $next,
        "{$label}: open=" . json_encode($open) . ', next_change=' . json_encode($next) . " (got {$c} " . json_encode($j['open'] ?? null) . ' ' . json_encode($j['next_change'] ?? null) . ')');
};

// ---------------------------------------------------------------- the document (UTC business, the seeded Mon–Fri 9–5)
$tz('UTC');
[$c, $j] = $ask('2026-03-09T10:00:00Z');                        // a Monday
check($c === 200 && ($j['schema'] ?? '') === 'os.business-hours/1', "the endpoint answers with its schema ({$c})");
check(($j['timezone'] ?? '') === 'UTC', 'the business timezone is in the answer');
check(count($j['days'] ?? []) === 7 && ($j['days'][0] ?? null) === ['weekday' => 1, 'name' => 'Monday', 'is_open' => true, 'opens' => '09:00', 'closes' => '17:00']
    && ($j['days'][6]['name'] ?? '') === 'Sunday' && ($j['days'][6]['is_open'] ?? null) === false, 'days: seven rows Monday to Sunday, as the settings screen presents them');
check(($j['at'] ?? '') === '2026-03-09T10:00:00Z' && ($j['local'] ?? '') === '2026-03-09T10:00:00+00:00', 'at (UTC) and local (business time) are echoed');
check(($j['open'] ?? null) === true && ($j['next_change'] ?? '') === '2026-03-09T17:00:00Z', 'Monday 10:00: open until 17:00');

$expect('exactly at opening', '2026-03-09T09:00:00Z', true, '2026-03-09T17:00:00Z');
$expect('one second before opening', '2026-03-09T08:59:59Z', false, '2026-03-09T09:00:00Z');
$expect('one second before closing', '2026-03-09T16:59:59Z', true, '2026-03-09T17:00:00Z');
$expect('exactly at closing the business is closed', '2026-03-09T17:00:00Z', false, '2026-03-10T09:00:00Z');
$expect('Friday evening: next opening is Monday', '2026-03-13T18:30:00Z', false, '2026-03-16T09:00:00Z');
$expect('Saturday', '2026-03-14T12:00:00Z', false, '2026-03-16T09:00:00Z');
$expect('Sunday 23:59:59', '2026-03-15T23:59:59Z', false, '2026-03-16T09:00:00Z');
$expect('Monday 00:00', '2026-03-16T00:00:00Z', false, '2026-03-16T09:00:00Z');

// ---------------------------------------------------------------- how `at` may be written
[$c, $j] = $ask('2026-03-09T12:30:00+02:00');
check($c === 200 && ($j['at'] ?? '') === '2026-03-09T10:30:00Z' && ($j['open'] ?? null) === true, "an offset is understood and at comes back in UTC ({$c} " . ($j['at'] ?? '') . ')');
[$c, $j] = $ask('2026-03-09T10:30Z');
check($c === 200 && ($j['at'] ?? '') === '2026-03-09T10:30:00Z', "seconds may be left out ({$c})");
[$c, $j] = $ask('2026-03-09T23:30:00-05:00');
check($c === 200 && ($j['at'] ?? '') === '2026-03-10T04:30:00Z' && ($j['open'] ?? null) === false && ($j['next_change'] ?? '') === '2026-03-10T09:00:00Z', 'an offset that crosses midnight lands on the right day');
foreach (['yesterday', '2026-03-09', '2026-03-09 10:00:00', '2026-03-09T10:00:00', '2026-02-30T10:00:00Z', '2026-13-01T10:00:00Z', '2026-03-09T25:00:00Z', '2026-03-09T10:61:00Z', '1741514400', ''] as $bad) {
    [$c, , $e] = $ask($bad);
    check($c === 422 && $e === 'invalid', 'at=' . json_encode($bad) . ": 422 invalid ({$c} {$e})");
}
[$c, $j] = $ask(null);
$now = time(); $got = strtotime((string) ($j['at'] ?? '')) ?: 0;
check($c === 200 && abs($now - $got) <= 120 && is_bool($j['open'] ?? null), "without at the instant is now ({$c})");
[$c2, $j2] = $ask((string) ($j['at'] ?? 'x'));
check($c2 === 200 && ($j2['open'] ?? 0) === ($j['open'] ?? 1) && ($j2['next_change'] ?? 0) === ($j['next_change'] ?? 1), 'and asking for that same instant gives the same answer');

// ---------------------------------------------------------------- a business timezone with daylight saving
$tz('America/New_York');
$expect('New York, a winter Monday 09:00 EST is 14:00Z', '2026-03-02T14:00:00Z', true, '2026-03-02T22:00:00Z');
$expect('13:59:59Z that day is before opening', '2026-03-02T13:59:59Z', false, '2026-03-02T14:00:00Z');
$expect('Friday evening before the clocks go forward: Monday opens at 09:00 EDT = 13:00Z', '2026-03-06T23:00:00Z', false, '2026-03-09T13:00:00Z');
$expect('Monday 13:00Z after the change is open, until 21:00Z', '2026-03-09T13:00:00Z', true, '2026-03-09T21:00:00Z');
$expect('Friday evening before the clocks go back: Monday opens at 09:00 EST = 14:00Z', '2026-10-30T22:00:00Z', false, '2026-11-02T14:00:00Z');
[$c, $j] = $ask('2026-07-01T16:00:00Z');
check($c === 200 && ($j['local'] ?? '') === '2026-07-01T12:00:00-04:00' && ($j['timezone'] ?? '') === 'America/New_York', 'local is written in business time with its offset');

// ---------------------------------------------------------------- the weekday is the business's, not UTC's
$tz('Pacific/Auckland');
$expect('Sunday 21:00Z is Monday 10:00 in Auckland: open', '2026-03-08T21:00:00Z', true, '2026-03-09T04:00:00Z');
$expect('Friday 20:30Z is Saturday morning in Auckland: closed until Monday 09:00 (+13:00)', '2026-03-13T20:30:00Z', false, '2026-03-15T20:00:00Z');
$tz('Asia/Kolkata');
$expect('a half-hour offset: 03:30Z is 09:00 in Kolkata', '2026-03-09T03:30:00Z', true, '2026-03-09T11:30:00Z');
$expect('03:29:59Z is not yet', '2026-03-09T03:29:59Z', false, '2026-03-09T03:30:00Z');

// ---------------------------------------------------------------- other weeks
$tz('UTC');
$week([3 => [true, '08:30', '12:15']]);                           // Wednesday mornings only
$expect('one open day: Monday waits for Wednesday 08:30', '2026-03-09T10:00:00Z', false, '2026-03-11T08:30:00Z');
$expect('Wednesday 12:14:59 is open', '2026-03-11T12:14:59Z', true, '2026-03-11T12:15:00Z');
$expect('Wednesday after closing waits a whole week', '2026-03-11T12:15:00Z', false, '2026-03-18T08:30:00Z');
[$c, $j] = $ask('2026-03-11T09:00:00Z');
check(($j['days'][2] ?? null) === ['weekday' => 3, 'name' => 'Wednesday', 'is_open' => true, 'opens' => '08:30', 'closes' => '12:15'], 'days follow the stored hours');
$week([6 => [true, '10:00', '14:00'], 7 => [true, '11:00', '15:00']]);
$expect('weekend trading: Saturday closes, Sunday opens next', '2026-03-14T14:00:00Z', false, '2026-03-15T11:00:00Z');
$expect('Sunday after closing: next Saturday', '2026-03-15T16:00:00Z', false, '2026-03-21T10:00:00Z');
$week([1 => [true, '00:00', '23:59'], 2 => [true, '00:00', '23:59']]);
$expect('a day that opens at midnight', '2026-03-09T00:00:00Z', true, '2026-03-09T23:59:00Z');
$expect('its last minute is closed, the next day opens at 00:00', '2026-03-09T23:59:30Z', false, '2026-03-10T00:00:00Z');
$week([]);
$expect('no day open at all: closed, and nothing to wait for', '2026-03-09T10:00:00Z', false, null);

// ---------------------------------------------------------------- a broken timezone setting must not break the read
$week($monFri);
$tz('Mars/Olympus_Mons');
[$c, $j] = $ask('2026-03-09T10:00:00Z');
check($c === 200 && ($j['timezone'] ?? '') === 'UTC' && ($j['open'] ?? null) === true, "an unknown business timezone is read as UTC ({$c})");
$tz('UTC');

// ---------------------------------------------------------------- the door
[$c] = http('GET', '/api/v1/business/hours.php');
check($c === 401, "no token: 401 ({$c})");
[$c] = http('GET', '/api/v1/business/hours.php', ['Authorization' => 'Bearer osapp_nope']);
check($c === 401, "a wrong token: 401 ({$c})");
[$c] = http('POST', '/api/v1/business/hours.php', $auth, []);
check($c === 405, "POST: 405 ({$c})");
$before = (int) q1('SELECT count(*) FROM activity_log');
$ask('2026-03-09T10:00:00Z');
check((int) q1('SELECT count(*) FROM activity_log') === $before, 'a read logs nothing');

// ---------------------------------------------------------------- the function itself
attempt('business_hours_state()', function () {
    require_once '/work/app/bootstrap.php';
    require_once '/work/app/features/settings/hours.php';
    check(function_exists('business_hours_state'), 'business_hours_state() exists in app/features/settings/hours.php');
    $hours = [];
    for ($d = 1; $d <= 7; $d++) { $hours[$d] = ['is_open' => $d <= 5, 'opens' => '09:00:00', 'closes' => '17:00:00']; }
    $r = business_hours_state($hours, new DateTimeImmutable('2026-03-06T23:00:00Z'), 'America/New_York');
    check(($r['open'] ?? null) === false && ($r['next_change'] ?? null) === '2026-03-09T13:00:00Z', 'closed over a DST weekend: ' . json_encode($r));
    $r = business_hours_state($hours, new DateTimeImmutable('2026-03-09T09:30:00-04:00'), 'America/New_York');
    check(($r['open'] ?? null) === true && ($r['next_change'] ?? null) === '2026-03-09T21:00:00Z', 'open, whatever zone the instant was written in: ' . json_encode($r));
    $r = business_hours_state([], new DateTimeImmutable('2026-03-09T10:00:00Z'), 'UTC');
    check(($r['open'] ?? null) === false && array_key_exists('next_change', $r) && $r['next_change'] === null, 'no hours at all: closed, null');
});
finish();
