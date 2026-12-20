# Task: the agent runner's cron evaluator — nicknames, `L` for the last day of the month, and `upcoming()`

Repository: MaluDB Business OS kernel. This task is **Python only** (3.12, standard library only — no packages can be installed).
You are in the repository root.

## Background

`mcp/agent_runner/cron.py` is "a small five-field cron evaluator: minute hour day-of-month month day-of-week, in a timezone" — it
decides when an agent's scheduled duty (`agent_duties.schedule_cron`) fires next. Its public surface today:

- `class CronError(ValueError)`
- `next_after(line: str, after: datetime, timezone: str = "UTC") -> datetime` — "the first matching minute strictly after `after`
  (aware), returned in UTC". Its one caller is `mcp/agent_runner/scheduler.py`.

People writing duties keep asking for three things. Add them.

## File

- EDIT `mcp/agent_runner/cron.py` — the only file you may change. Update the module docstring to mention what you add.

Everything it accepts today must keep meaning exactly what it means today (lists, ranges, steps, month and weekday names, `7` for
Sunday, "when BOTH day fields are restricted a time matches if EITHER does", strictly-after, the timezone handling, every line it
refuses with `CronError`). `parse()` is internal — `next_after` is its only caller — so you may change what it returns.

## 1. Nicknames

A schedule may be one of these words instead of five fields; each means exactly the five-field line beside it:

| Nickname | Means |
| --- | --- |
| `@hourly` | `0 * * * *` |
| `@daily`, `@midnight` | `0 0 * * *` |
| `@weekly` | `0 0 * * 0` (Sunday 00:00) |
| `@monthly` | `0 0 1 * *` |
| `@yearly`, `@annually` | `0 0 1 1 *` |

- Case-insensitive (`@Daily`), surrounding whitespace is ignored, and the timezone applies as for any line (`@daily` in
  `America/New_York` is local midnight).
- A nickname stands alone: `@daily 5`, `@daily * * * *`, an unknown one (`@reboot`, `@every 5m`, `@dayly`), a bare `@` or `@ daily`
  raise `CronError`. A word without the `@` (`daily`) is not a nickname.

## 2. `L` in the day-of-month field

- `L` (or `l`) in the **third field** means the last day of that month — 28, 29, 30 or 31 as the month and year have it, on the
  calendar of the schedule's timezone. `0 18 L * *` fires at 18:00 on the last day of every month.
- It may stand alone or be one item of a list beside ordinary items: `15,L`, `L,1`, `1-3,L`. A day that is both listed and the last
  day (`31,L` in July, `28,L` in a 28-day February) fires once, not twice.
- It combines with the other fields as any day-of-month does: with a month (`0 0 L feb *`), and with a restricted day-of-week under
  the existing either-rule (`0 9 L * fri` fires every Friday and on the last day).
- `L` counts as a restriction of the day-of-month field (it is not `*`).
- Not supported, and therefore `CronError`: `L` in any other field (`L * * * *`, `* L * * *`, `* * * L *`, `* * * * L`), `L` as part
  of a range or with a step or an offset (`1-L`, `L-3`, `L/2`), and anything else containing it (`LL`, `L1`, `5L`).

## 3. `upcoming()`

```python
def upcoming(line: str, after: datetime, count: int = 5, timezone: str = "UTC") -> list[datetime]:
    """The next `count` matching minutes strictly after `after` (aware), oldest first, in UTC."""
```

- A `list` of exactly `count` aware datetimes in UTC (UTC offset zero), strictly increasing, all later than `after`; the first is what
  `next_after(line, after, timezone)` answers, each next one what `next_after` answers after the one before it.
- `count` must be an `int` from 1 to 100. Anything else — `0`, a negative number, `101`, a float such as `2.5`, a string, `None` —
  raises `CronError`.
- A line or a timezone that `next_after` refuses raises the same `CronError` here.
- `after` may be aware in any zone.

## Constraints

- Standard library only (`datetime`, `zoneinfo` are already imported). The module's own docstring gives the reason: "no dependency to
  install on every office VM".
- Every refusal is a `CronError` (keep it a subclass of `ValueError`) — never a bare `ValueError`, `KeyError`, `IndexError` or `TypeError`
  escaping from a bad line or a bad `count`.
- Keep `next_after`'s signature and its return type (an aware datetime in UTC).
- Daylight-saving edge cases (a local time that does not exist or exists twice) are out of scope: leave that behaviour as it is.

## Checking your work

```bash
# The existing expectations are the class `Cron` in mcp/agent_runner/tests/test_runner.py. That file imports packages that are not
# installed in this sandbox, so read it rather than run it, and try its lines yourself:
cd mcp && python3 - <<'PY'
from datetime import datetime, timezone
from agent_runner import cron
t = datetime(2026, 9, 19, 10, 7, tzinfo=timezone.utc)
print(cron.next_after("@weekly", t))                 # 2026-09-20 00:00 UTC
print(cron.next_after("0 18 L * *", t))              # 2026-09-30 18:00 UTC
print(cron.upcoming("0 9 * * 1-5", t, 3))            # Mon 21, Tue 22, Wed 23 September, 09:00 UTC
PY
```

Try the ends of months of every length (February in 2026 and in 2028), a year's end, a list with `L`, `L` with a weekday, a timezone
east and west of UTC, and every refusal listed above. Do not commit scratch scripts.

## Done when

- The nicknames, `L` and `upcoming()` behave as specified, and every existing line and refusal behaves as before.

Finish with a three-line summary of what you changed.
