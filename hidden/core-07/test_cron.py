"""Hidden acceptance test for core-07. One line per check, then 'N passed, M failed'."""
import sys
from datetime import datetime, timedelta, timezone

passed = failed = 0


def check(cond, label):
    global passed, failed
    if cond:
        passed += 1
    else:
        failed += 1
    print(("PASS " if cond else "FAIL ") + label)


def finish():
    print(f"{passed} passed, {failed} failed")
    sys.exit(0 if failed == 0 else 1)


sys.path.insert(0, "/work/mcp")
try:
    from agent_runner import cron
except Exception as exc:                                   # noqa: BLE001
    check(False, f"importing agent_runner.cron: {type(exc).__name__}: {exc}")
    finish()

UTC = timezone.utc


def at(text):
    return datetime.fromisoformat(text).replace(tzinfo=UTC)


def fmt(t):
    return t.astimezone(UTC).strftime("%Y-%m-%d %H:%M")


def nxt(line, after, tz="UTC"):
    return fmt(cron.next_after(line, at(after), tz))


def expect(label, fn, want):
    try:
        got = fn()
    except Exception as exc:                               # noqa: BLE001
        check(False, f"{label} — raised {type(exc).__name__}: {exc}")
        return
    check(got == want, f"{label} (want {want}, got {got})")


def refuses(label, fn):
    try:
        got = fn()
    except cron.CronError:
        check(True, label)
    except Exception as exc:                               # noqa: BLE001
        check(False, f"{label} — raised {type(exc).__name__} instead of CronError: {exc}")
    else:
        check(False, f"{label} — no error, answered {got!r}")


# ------------------------------------------------------------------ what already worked
expect("*/15 * * * *", lambda: nxt("*/15 * * * *", "2026-09-19 10:07"), "2026-09-19 10:15")
expect("0 9 * * 1-5 from a Saturday", lambda: nxt("0 9 * * 1-5", "2026-09-19 10:07"), "2026-09-21 09:00")
expect("30 17 1 * *", lambda: nxt("30 17 1 * *", "2026-09-19 10:07"), "2026-10-01 17:30")
expect("0 0 1 jan *", lambda: nxt("0 0 1 jan *", "2026-09-19 10:07"), "2027-01-01 00:00")
expect("strictly after", lambda: nxt("0 8 * * mon,thu", "2026-09-21 08:00"), "2026-09-24 08:00")
expect("7 is Sunday", lambda: nxt("0 8 * * 7", "2026-09-19 10:07"), "2026-09-20 08:00")
expect("a timezone", lambda: nxt("0 9 * * *", "2026-09-19 10:07", "America/New_York"), "2026-09-19 13:00")
expect("both day fields restricted: either", lambda: nxt("0 9 15 * mon", "2026-09-19 10:07"), "2026-09-21 09:00")
for bad in ("", "* * * *", "61 * * * *", "* * * * mon-xyz", "*/0 * * * *", "* * * * * *"):
    refuses(f"still refused: {bad!r}", lambda bad=bad: nxt(bad, "2026-09-19 10:07"))
refuses("still refused: an unknown timezone", lambda: nxt("0 9 * * *", "2026-09-19 10:07", "Mars/Olympus"))
refuses("still refused: 31 February never fires", lambda: nxt("0 0 31 2 *", "2026-09-19 10:07"))

# ------------------------------------------------------------------ nicknames
expect("@hourly", lambda: nxt("@hourly", "2026-09-19 10:07"), "2026-09-19 11:00")
expect("@hourly at the top of the hour is strictly after", lambda: nxt("@hourly", "2026-09-19 11:00"), "2026-09-19 12:00")
expect("@daily", lambda: nxt("@daily", "2026-09-19 10:07"), "2026-09-20 00:00")
expect("@midnight", lambda: nxt("@midnight", "2026-12-31 23:59"), "2027-01-01 00:00")
expect("@weekly is Sunday midnight", lambda: nxt("@weekly", "2026-09-21 10:07"), "2026-09-27 00:00")
expect("@weekly from a Sunday morning", lambda: nxt("@weekly", "2026-09-20 00:00"), "2026-09-27 00:00")
expect("@monthly", lambda: nxt("@monthly", "2026-09-19 10:07"), "2026-10-01 00:00")
expect("@yearly", lambda: nxt("@yearly", "2026-09-19 10:07"), "2027-01-01 00:00")
expect("@annually", lambda: nxt("@annually", "2027-01-01 00:00"), "2028-01-01 00:00")
expect("a nickname in capitals", lambda: nxt("@Daily", "2026-09-19 10:07"), "2026-09-20 00:00")
expect("@HOURLY", lambda: nxt("@HOURLY", "2026-09-19 10:07"), "2026-09-19 11:00")
expect("spaces around a nickname", lambda: nxt("  @monthly \n", "2026-09-19 10:07"), "2026-10-01 00:00")
expect("@daily in New York is 04:00 UTC in summer", lambda: nxt("@daily", "2026-09-19 10:07", "America/New_York"), "2026-09-20 04:00")
expect("@daily in New York is 05:00 UTC in winter", lambda: nxt("@daily", "2026-12-19 10:07", "America/New_York"), "2026-12-20 05:00")
expect("@weekly in Tokyo: Sunday 00:00 JST is Saturday 15:00 UTC", lambda: nxt("@weekly", "2026-09-21 10:07", "Asia/Tokyo"), "2026-09-26 15:00")
for bad in ("@reboot", "@every 5m", "@", "@daily 5", "@daily * * * *", "@dayly", "daily", "@ daily"):
    refuses(f"refused: {bad!r}", lambda bad=bad: nxt(bad, "2026-09-19 10:07"))

# ------------------------------------------------------------------ L: the last day of the month
expect("L in a 30-day month", lambda: nxt("0 18 L * *", "2026-09-19 10:07"), "2026-09-30 18:00")
expect("L in a 31-day month", lambda: nxt("0 18 L * *", "2026-10-01 00:00"), "2026-10-31 18:00")
expect("L in February", lambda: nxt("0 18 L * *", "2026-02-01 00:00"), "2026-02-28 18:00")
expect("L in a leap February", lambda: nxt("0 18 L * *", "2028-02-01 00:00"), "2028-02-29 18:00")
expect("28 February of a leap year is not the last day", lambda: nxt("0 18 L * *", "2028-02-28 17:00"), "2028-02-29 18:00")
expect("L on the last day before the time", lambda: nxt("0 18 L * *", "2026-09-30 17:59"), "2026-09-30 18:00")
expect("L at the time itself moves to the next month", lambda: nxt("0 18 L * *", "2026-09-30 18:00"), "2026-10-31 18:00")
expect("L across the year's end", lambda: nxt("59 23 L * *", "2026-12-31 23:59"), "2027-01-31 23:59")
expect("a small l", lambda: nxt("0 18 l * *", "2026-09-19 10:07"), "2026-09-30 18:00")
expect("L with every minute of the last day", lambda: nxt("* * L * *", "2026-09-19 10:07"), "2026-09-30 00:00")
expect("L in a list: 15,L before the 15th", lambda: nxt("0 9 15,L * *", "2026-09-01 00:00"), "2026-09-15 09:00")
expect("L in a list: 15,L after the 15th", lambda: nxt("0 9 15,L * *", "2026-09-15 09:00"), "2026-09-30 09:00")
expect("L first in a list: L,1", lambda: nxt("0 9 L,1 * *", "2026-09-30 09:00"), "2026-10-01 09:00")
expect("L with a range beside it: 1-3,L", lambda: nxt("0 9 1-3,L * *", "2026-09-03 09:00"), "2026-09-30 09:00")
expect("L with a month: the last day of February, from March", lambda: nxt("0 0 L feb *", "2026-03-01 00:00"), "2027-02-28 00:00")
expect("L with a month list", lambda: nxt("0 0 L 4,6 *", "2026-04-30 00:00"), "2026-06-30 00:00")
expect("L and a weekday: either matches (a Friday first)", lambda: nxt("0 9 L * fri", "2026-09-19 10:07"), "2026-09-25 09:00")
expect("L and a weekday: either matches (the last day first)", lambda: nxt("0 9 L * fri", "2026-09-26 00:00"), "2026-09-30 09:00")
expect("L in Tokyo: the month ends by the local calendar", lambda: nxt("0 23 L * *", "2026-04-29 15:00", "Asia/Tokyo"), "2026-04-30 14:00")
expect("L in Los Angeles: 30 Sep 20:00 local is 1 Oct 03:00 UTC", lambda: nxt("0 20 L * *", "2026-09-19 10:07", "America/Los_Angeles"), "2026-10-01 03:00")
for bad in ("L * * * *", "* L * * *", "* * * L *", "* * * * L", "0 0 L-3 * *", "0 0 1-L * *", "0 0 L/2 * *", "0 0 LL * *", "0 0 L1 * *", "0 0 * * 5L"):
    refuses(f"refused: {bad!r}", lambda bad=bad: nxt(bad, "2026-09-19 10:07"))

# ------------------------------------------------------------------ upcoming()
check(callable(getattr(cron, "upcoming", None)), "cron.upcoming exists")


def up(line, after, *args, **kwargs):
    return [fmt(t) for t in cron.upcoming(line, at(after), *args, **kwargs)]


expect("upcoming: the next four quarter hours", lambda: up("*/15 * * * *", "2026-09-19 10:07", 4),
       ["2026-09-19 10:15", "2026-09-19 10:30", "2026-09-19 10:45", "2026-09-19 11:00"])
expect("upcoming: five by default", lambda: len(cron.upcoming("@hourly", at("2026-09-19 10:07"))), 5)
expect("upcoming: one", lambda: up("0 9 * * *", "2026-09-19 10:07", 1), ["2026-09-20 09:00"])
expect("upcoming: the first is next_after's", lambda: up("0 9 * * 1-5", "2026-09-19 10:07", 3)[0], nxt("0 9 * * 1-5", "2026-09-19 10:07"))
expect("upcoming: weekdays skip the weekend", lambda: up("0 9 * * 1-5", "2026-09-17 10:00", 3),
       ["2026-09-18 09:00", "2026-09-21 09:00", "2026-09-22 09:00"])
expect("upcoming: month ends", lambda: up("0 0 L * *", "2026-11-15 00:00", 4),
       ["2026-11-30 00:00", "2026-12-31 00:00", "2027-01-31 00:00", "2027-02-28 00:00"])
expect("upcoming: 28,L in a plain February fires once that day", lambda: up("0 0 28,L 2 *", "2026-01-01 00:00", 3),
       ["2026-02-28 00:00", "2027-02-28 00:00", "2028-02-28 00:00"])
expect("upcoming: 31,L — the 31st and the last day are one firing", lambda: up("0 12 31,L * *", "2026-07-01 00:00", 4),
       ["2026-07-31 12:00", "2026-08-31 12:00", "2026-09-30 12:00", "2026-10-31 12:00"])
expect("upcoming: a nickname", lambda: up("@monthly", "2026-11-15 00:00", 3), ["2026-12-01 00:00", "2027-01-01 00:00", "2027-02-01 00:00"])
expect("upcoming: leap days", lambda: up("0 0 29 2 *", "2026-01-01 00:00", 2), ["2028-02-29 00:00", "2032-02-29 00:00"])
expect("upcoming: a timezone as the fourth argument", lambda: up("0 9 * * *", "2026-09-19 10:07", 2, "America/New_York"),
       ["2026-09-19 13:00", "2026-09-20 13:00"])
expect("upcoming: timezone by keyword", lambda: up("0 9 * * *", "2026-09-19 10:07", count=2, timezone="Asia/Tokyo"),
       ["2026-09-20 00:00", "2026-09-21 00:00"])
expect("upcoming: a hundred", lambda: len(cron.upcoming("* * * * *", at("2026-09-19 10:07"), 100)), 100)


def strictly_rising():
    ts = cron.upcoming("7,37 */3 * * *", at("2026-09-19 10:07"), 40)
    return all(a < b for a, b in zip(ts, ts[1:])) and ts[0] > at("2026-09-19 10:07")


expect("upcoming: strictly rising, all after the start", strictly_rising, True)
expect("upcoming: aware datetimes in UTC", lambda: all(t.tzinfo is not None and t.utcoffset() == timedelta(0)
                                                       for t in cron.upcoming("0 9 * * *", at("2026-09-19 10:07"), 3, "America/New_York")), True)
expect("upcoming: answers a list", lambda: type(cron.upcoming("@daily", at("2026-09-19 10:07"), 2)).__name__, "list")
expect("upcoming: an aware start in another zone", lambda: [fmt(t) for t in cron.upcoming(
    "0 9 * * *", datetime(2026, 9, 19, 12, 0, tzinfo=timezone(timedelta(hours=2))), 1)], ["2026-09-20 09:00"])
for label, bad in (("0", 0), ("-1", -1), ("101", 101), ("2.5", 2.5), ("'3'", "3"), ("None", None)):
    refuses(f"upcoming: count {label} is refused", lambda bad=bad: cron.upcoming("@daily", at("2026-09-19 10:07"), bad))
refuses("upcoming: a bad line is refused", lambda: cron.upcoming("61 * * * *", at("2026-09-19 10:07"), 2))
refuses("upcoming: an unknown nickname is refused", lambda: cron.upcoming("@fortnightly", at("2026-09-19 10:07"), 2))
refuses("upcoming: an unknown timezone is refused", lambda: cron.upcoming("@daily", at("2026-09-19 10:07"), 2, "Mars/Olympus"))

# ------------------------------------------------------------------ the scheduler's use of it is intact
expect("next_after still answers an aware UTC datetime", lambda: (lambda t: (t.tzinfo is not None, t.utcoffset()))(
    cron.next_after("@daily", at("2026-09-19 10:07"), "America/New_York")), (True, timedelta(0)))
check(issubclass(cron.CronError, ValueError), "CronError is still a ValueError")
finish()
