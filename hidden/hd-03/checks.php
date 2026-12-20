<?php
require __DIR__ . '/lib.php';
$W = world();
$owner = as_member(1);
$IT = $W['it'];
function at(string $ts, string $subject): int
{
    $id = mkticket($GLOBALS['W']['jo'], $GLOBALS['IT'], 'SMOKE ' . $subject);
    q('UPDATE tickets SET created_at = CAST(:ts AS timestamptz) WHERE id = :id', ['ts' => $ts, 'id' => $id]);
    return $id;
}
function zone(string $z): void { q('UPDATE app_settings SET timezone = :z WHERE id = 1', ['z' => $z]); }
/** The IT queue's row of a report as cells (strings), or null. */
function row(string $report, string $from, string $to, string $extra = ''): ?array
{
    [$c, $d] = screen($GLOBALS['owner'], "/reports/$report?queue={$GLOBALS['IT']}&from=$from&to=$to$extra");
    $GLOBALS['last'] = $d;
    if ($c !== 200) { return null; }
    foreach ($d['rows'] ?? [] as $r) { if (($r[0] ?? '') === 'SMOKE IT help') { return $r; } }
    return null;
}
function created(string $from, string $to): ?string { $r = row('volume', $from, $to); return $r[1] ?? null; }

$A = at('2026-03-10 00:00:00+00', 'A'); $B = at('2026-03-10 12:00:00+00', 'B'); $C = at('2026-03-10 23:59:59+00', 'C');
$D = at('2026-03-11 00:00:00+00', 'D'); $E = at('2026-03-09 23:59:59+00', 'E'); $F = at('2026-03-11 03:30:00+00', 'F');
$G = at('2026-03-09 03:59:00+00', 'G'); $H = at('2026-03-09 04:30:00+00', 'H'); $I = at('2026-11-02 04:30:00+00', 'I');
chk('fixture: created_at is kept as written', fn () => one("SELECT to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM tickets WHERE id = :i", ['i' => $C]) === '2026-03-10 23:59:59');

zone('UTC');
chk('UTC: a one-day period (from = to) counts that whole day: 00:00:00, noon and 23:59:59', fn () => created('2026-03-10', '2026-03-10') === '3');
chk('UTC: the period\'s last day is included (Mar 9 → Mar 10 = 6 tickets)', fn () => created('2026-03-09', '2026-03-10') === '6');
chk('UTC: the day after the period is not (Mar 1 → Mar 9 = 3; midnight of Mar 10 belongs to Mar 10)', fn () => created('2026-03-01', '2026-03-09') === '3');
chk('UTC: the period\'s first day starts at 00:00:00 (Mar 11 → Mar 11 = 2)', fn () => created('2026-03-11', '2026-03-11') === '2');
chk('UTC: the JSON names the period: from, to, days = 1, timezone', function () {
    row('volume', '2026-03-10', '2026-03-10');
    $p = $GLOBALS['last']['period'] ?? [];
    return ($p['from'] ?? '') === '2026-03-10' && ($p['to'] ?? '') === '2026-03-10' && ($p['days'] ?? 0) === 1 && ($p['timezone'] ?? '') === 'UTC';
});
chk('UTC: grouped by day, the last day has its own row with its count', function () {
    [$c, $d] = screen($GLOBALS['owner'], "/reports/volume?queue={$GLOBALS['IT']}&from=2026-03-09&to=2026-03-11&group_by=day");
    $by = [];
    foreach ($d['rows'] ?? [] as $r) { $by[$r[0]] = $r[1]; }
    return $c === 200 && ($by['2026-03-09'] ?? null) === '3' && ($by['2026-03-10'] ?? null) === '3' && ($by['2026-03-11'] ?? null) === '2';
});
chk('UTC: tickets solved on the last day count in the resolution report', function () use ($B, $C) {
    q("UPDATE tickets SET solved_at = '2026-03-12 22:00:00+00' WHERE id = :i", ['i' => $B]);
    q("UPDATE tickets SET solved_at = '2026-03-13 00:00:00+00' WHERE id = :i", ['i' => $C]);
    $in = row('resolution', '2026-03-12', '2026-03-12');
    $range = row('resolution', '2026-03-01', '2026-03-12');
    $before = row('resolution', '2026-03-01', '2026-03-11');
    return ($in[1] ?? null) === '1' && ($range[1] ?? null) === '1' && ($before[1] ?? null) === '0';
});
chk('UTC: the volume report\'s Solved column counts the last day too', fn () => (row('volume', '2026-03-12', '2026-03-12')[2] ?? null) === '1');
chk('UTC: the CSV export of a one-day period carries the same count', function () {
    $r = req('GET', "/reports/volume?queue={$GLOBALS['IT']}&from=2026-03-10&to=2026-03-10&format=csv", ['jar' => $GLOBALS['owner']]);
    foreach (preg_split('/\r\n|\n/', $r['body']) as $line) { $cells = str_getcsv($line); if (($cells[0] ?? '') === 'SMOKE IT help') { return $r['code'] === 200 && ($cells[1] ?? '') === '3'; } }
    return false;
});
chk('UTC: with no dates the period is the last 30 days and includes today', function () {
    $count = static function (): array {
        [$c, $d] = screen($GLOBALS['owner'], "/reports/volume?queue={$GLOBALS['IT']}");
        $n = null;
        foreach ($d['rows'] ?? [] as $r) { if (($r[0] ?? '') === 'SMOKE IT help') { $n = (int) $r[1]; } }
        return [$c, $d, $n];
    };
    [, , $n0] = $count();
    at(gmdate('Y-m-d H:i:s') . '+00', 'today');
    [$c, $d, $n1] = $count();
    return $c === 200 && ($d['period']['days'] ?? 0) === 30 && ($d['period']['to'] ?? '') === gmdate('Y-m-d') && $n0 !== null && $n1 === $n0 + 1;
});
chk('a period in the wrong order is still refused (422)', fn () => req('GET', '/reports/volume?from=2026-03-10&to=2026-03-09', ['jar' => $owner, 'headers' => JSONH])['code'] === 422);
chk('a period of 366 days is allowed, 367 is refused', function () use ($owner) {
    $ok = req('GET', '/reports/volume?from=2025-03-11&to=2026-03-11', ['jar' => $owner, 'headers' => JSONH]);
    $no = req('GET', '/reports/volume?from=2025-03-10&to=2026-03-11', ['jar' => $owner, 'headers' => JSONH]);
    return $ok['code'] === 200 && (json_decode($ok['body'], true)['data']['period']['days'] ?? 0) === 366 && $no['code'] === 422;
});

zone('America/New_York');
chk('New York: Mar 10 is the local day (04:00Z → 04:00Z): late-evening local tickets are in, the UTC-midnight one of the evening before is out', fn () => created('2026-03-10', '2026-03-10') === '4');
chk('New York: the JSON names the business zone', fn () => ($GLOBALS['last']['period']['timezone'] ?? '') === 'America/New_York');
chk('New York: the 23-hour day of the spring DST change (Mar 8) ends at local midnight, not 24 h after it began', fn () => created('2026-03-08', '2026-03-08') === '1');
chk('New York: the 25-hour day of the autumn DST change (Nov 1) includes its last hour', fn () => created('2026-11-01', '2026-11-01') === '1');
chk('New York: a range ending on the DST day (Mar 1 → Mar 8)', fn () => created('2026-03-01', '2026-03-08') === '1');
zone('Asia/Tokyo');
chk('Tokyo: Mar 10 is 15:00Z the day before → 15:00Z', fn () => created('2026-03-10', '2026-03-10') === '3');
zone('UTC');
finish();
