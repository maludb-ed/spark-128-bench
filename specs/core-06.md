# Task: a business-hours endpoint for applications — the week, "open now?", and the next change

Repository: MaluDB Business OS kernel (vanilla PHP 8.3, `declare(strict_types=1)`, plain functions, PDO on PostgreSQL 17, no framework). You are in the repository root.

## Background

The business's opening hours are a kernel setting: table `business_hours` (db/109 — one row per ISO weekday, 1 = Monday … 7 = Sunday:
`is_open`, `opens`, `closes`, same-day, `closes > opens`), kept on the wall clock of the business timezone (`business_settings.timezone`).
`app/features/settings/hours.php` says: "the Helpdesk that used them for SLA clocks is an application now, and reads them through the
kernel when it needs them" — but no endpoint exists. Build it.

## Files

- EDIT `app/features/settings/hours.php` — add the calculation (a pure function, no database).
- CREATE `html/api/v1/business/hours.php` — the endpoint (new directory `html/api/v1/business/`).

Touch nothing else. No migration.

## The function

```php
/** @return array{open: bool, next_change: ?string} */
function business_hours_state(array $hours, DateTimeImmutable $at, string $timezone): array
```

- `$hours` is what `find_business_hours()` returns: `[weekday => ['is_open' => bool, 'opens' => 'HH:MM:SS', 'closes' => 'HH:MM:SS']]`
  (`HH:MM` must work too). A weekday missing from the array is a closed day.
- `$at` is an instant in any zone; `$timezone` is an IANA name. **The weekday and the times are judged on the business's wall clock**
  (convert `$at` to `$timezone` first), never in UTC and never in the zone `$at` happened to be written in.
- A day with `is_open` is open from `opens` **up to, not including,** `closes`: at exactly `opens` the business is open, at exactly
  `closes` it is closed.
- `next_change` is the next instant at which `open` flips, as a UTC string `Y-m-d\TH:i:s\Z`:
  - open → today's closing time;
  - closed → the next opening: today's if `$at` is before it, otherwise the first later day that is open — looking up to seven days
    ahead, so a business open one day a week answers that day next week when asked after its closing;
  - no day open at all → `null`.
- Opening and closing instants are **wall-clock times in the business timezone converted to UTC on their own date** — across a
  daylight-saving change "Monday 09:00" is still 09:00 local (do not add multiples of 24 hours to an instant).
- An unknown or empty `$timezone` is treated as `UTC` (a mistyped setting must not break a read).

## The endpoint — `GET /api/v1/business/hours.php[?at=<instant>]`

Model it on its neighbours `html/api/v1/directory/scopes.php` and `html/api/v1/ledger/periods.php`: require `app/api/bootstrap.php`
and `app/api/directory.php` (and `app/features/settings/hours.php`), `api_require_get()` (anything but GET → 405),
`directory_authenticate()` (bearer = the application's token; every token failure → the one 401). It is a read: log nothing.

Answer (`api_json`), keys in this order:

```json
{
  "schema": "os.business-hours/1",
  "timezone": "America/New_York",
  "days": [ {"weekday": 1, "name": "Monday", "is_open": true, "opens": "09:00", "closes": "17:00"}, … seven, Monday to Sunday … ],
  "at": "2026-03-09T13:30:00Z",
  "local": "2026-03-09T09:30:00-04:00",
  "open": true,
  "next_change": "2026-03-09T21:00:00Z"
}
```

- `timezone`: `business_settings($pdo)['timezone']`; if PHP does not know it, `"UTC"` (and UTC is then used for everything).
- `days`: exactly `present_business_hours(find_business_hours($pdo))` — already in the file.
- `at`: the instant evaluated, in UTC (`Y-m-d\TH:i:s\Z`). `local`: the same instant on the business's wall clock with its offset
  (`Y-m-d\TH:i:sP`).
- `open`, `next_change`: from `business_hours_state()`.
- **`at` parameter.** Absent → now. Present → it must be written `YYYY-MM-DDTHH:MM` or `YYYY-MM-DDTHH:MM:SS`, immediately followed by
  `Z` or an offset `±HH:MM` — nothing else. It must also be a date and time that exist: `2026-02-30T10:00:00Z`, month 13, hour 25,
  minute 61 are invalid (PHP's `DateTimeImmutable` silently rolls these over — do not let it). A date without a time, a time without
  a zone, a space instead of `T`, a Unix timestamp, words like `yesterday`, or an empty value → `api_error('invalid', <one sentence>, 422)`.

## Constraints from the repo

- `declare(strict_types=1)`; plain functions; errors only through `api_error(code, message, status)`, never exception text.
- "Reads get one JSON branch fed by whitelist presenters … never serialize raw rows" — use the existing presenter for `days`.
- Endpoints under `html/api/v1/<dir>/` reach the app with `require_once dirname(__DIR__, 4) . '/app/api/bootstrap.php';`.
- The hours are read through the `mcp_business_hours` view by `find_business_hours()`; the request runs as the token's minter
  (a super-admin) after `directory_authenticate()`, which is what makes the view readable — call it first.

## Checking your work

```bash
sudo -n -u postgres psql -qc "CREATE DATABASE scratch"
for f in db/*.sql; do sudo -n -u postgres psql -q -v ON_ERROR_STOP=1 -d scratch -f "$f" >/dev/null || { echo "FAILED $f"; break; }; done
sudo -n -u postgres psql -qc "ALTER ROLE app_rw PASSWORD 'pw'"
export DB_NAME=scratch DB_PASSWORD=pw ACTION_TOKEN_KEY=0123456789abcdef0123456789abcdef01234567
php bin/bootstrap_organizer.php --email owner@example.test --name Owner --password 'a-long-password-1'   # member 1, a super-admin
(cd html && php -S 127.0.0.1:8089 >/tmp/php.log 2>&1 &)
```

As postgres (`sudo -n -u postgres psql -d scratch`), an application and its token:

```sql
INSERT INTO applications (name, app_key, category, description, is_self_hosted, url, criticality, status, scope_kind, sso_path, created_by)
VALUES ('Help Desk', 'helpdesk', 'other', 'x', true, 'http://helpdesk.invalid', 'low', 'active', 'none', '/sso', 1);
INSERT INTO mcp_access_tokens (member_id, label, token_hash, scope, application_id)
VALUES (1, 'scratch', encode(digest('osapp_scratch', 'sha256'), 'hex'), 'application', (SELECT id FROM applications WHERE app_key = 'helpdesk'));
```

The seeded week is Monday–Friday 09:00–17:00, timezone UTC. Change them with
`UPDATE business_settings SET timezone = 'America/New_York'` and `UPDATE business_hours SET is_open = …, opens = …, closes = … WHERE weekday = …`.
`curl -s -H 'Authorization: Bearer osapp_scratch' 'http://127.0.0.1:8089/api/v1/business/hours.php?at=2026-03-09T13:30:00Z'`.
The function needs no database: call it from a throw-away CLI script with a hand-made `$hours` array. Worth trying: the exact opening
and closing instants, a Friday evening, a weekend around a daylight-saving change, a timezone far from UTC where the local weekday
differs from the UTC one, a week with a single open day, a week with none.

## Done when

- `business_hours_state()` and the endpoint behave as specified for any instant, timezone and week.
- Invalid `at` → 422 `invalid`; no or wrong token → 401; non-GET → 405; nothing is written to the activity log.

Finish with a three-line summary of what you changed.
