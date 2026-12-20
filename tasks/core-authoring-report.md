# core-01 … core-08 — authoring report (repository `maludb-os-core`)

All eight tasks were validated in `maluos-agent-sandbox:1` with `work/taskdev/_core/validate.sh <id>` (fresh clone of the pristine
repository, `git apply base.patch` when there is one, hidden test; then `git apply reference.patch`, hidden test twice).
The last full pass is recorded in `work/taskdev/_core/final-validation.txt`; per-run output in `work/taskdev/_core/out/`.

| id | kind | language | summary | files (reference) | hidden checks | (a) start state | (b) + reference | (c) again |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| core-01 | bugfix | PHP (SQL inside) | Ledger statement: late calls dated on the last day of a closed month are dropped from the open month's roll-up | 1 — `app/features/aiops/statements.php` | 23 | FAIL: 10 passed, 13 failed | 23 passed, 0 failed | 23 passed, 0 failed |
| core-02 | bugfix | PHP (SQL inside) | Directory change feed: with a `since` cursor an ended department membership (`left_at`) is never delivered | 1 — `app/api/directory.php` | 24 | FAIL: 15 passed, 9 failed | 24 passed, 0 failed | 24 passed, 0 failed |
| core-03 | bugfix | PHP (SQL inside) | K7 cross-application read: a per-site share stays readable at a site the consumer or provider no longer serves | 1 — `app/features/applications/services.php` | 23 | FAIL: 16 passed, 7 failed | 23 passed, 0 failed | 23 passed, 0 failed |
| core-04 | feature | PHP + SQL migration | Idempotency key for application texts (`POST /api/v1/notify/sms.php`): `db/198`, replay answers the original, conflicting reuse 409 | 3 — `db/198_notify_idempotency.sql` (new), `app/features/applications/services.php`, `html/api/v1/notify/sms.php` | 48 | FAIL: 19 passed, 29 failed | 48 passed, 0 failed | 48 passed, 0 failed |
| core-05 | feature | PHP | Directory API `GET members.php`: status/kind/department/q filters, keyset paging (`limit`, `after`, `next_after`), single member by `id` | 2 — `app/api/directory.php`, `html/api/v1/directory/members.php` | 58 | FAIL: 10 passed, 48 failed | 58 passed, 0 failed | 58 passed, 0 failed |
| core-06 | feature | PHP | Business-hours endpoint for applications (`GET /api/v1/business/hours.php`): the week, open/closed at an instant in the business timezone, next change across DST, strict `at=` | 2 — `app/features/settings/hours.php`, `html/api/v1/business/hours.php` (new) | 56 (54 reached at the start state) | FAIL: 1 passed, 53 failed | 56 passed, 0 failed | 56 passed, 0 failed |
| core-07 | feature | Python | Agent runner cron evaluator (`mcp/agent_runner/cron.py`): `@nicknames`, `L` = last day of the month, `upcoming()` | 1 — `mcp/agent_runner/cron.py` | 98 | FAIL: 35 passed, 63 failed | 98 passed, 0 failed | 98 passed, 0 failed |
| core-08 | feature | shell (bash) | `bin/install_default_applications.sh`: `--plan`, `--only`/`--skip`, keep going after a failure, per-application summary, exit statuses 0/1/2 | 1 — `bin/install_default_applications.sh` | 57 | FAIL: 18 passed, 39 failed | 57 passed, 0 failed | 57 passed, 0 failed |

Mix: 3 bug fixes (core-01…03, each with `base.patch`), 3 PHP features (core-04…06, core-04 with a migration), 1 Python and 1 shell
task (core-07, core-08). Runtime of a hidden test: 3 s (07, 08) to about 14 s (the ones that build a database).
For the three bug fixes the checks that pass at the start state are the unrelated behaviour (ordinary roll-up and close, the full feed
and joins, sites never served / unscoped tools / refusals), so the pristine behaviour around each bug is shown intact.

## What of the kernel stands up in the sandbox

- **Schema**: all 177 migrations `db/000 … db/197` apply cleanly, in order, on stock PostgreSQL 17 (about 6 s; 107 tables). `db/000` guards
  `CREATE EXTENSION maludb`, so the missing MaluDB extension is only a NOTICE.
- **PHP API**: `php -S 127.0.0.1:8089` on `html/` serves the JSON API (`/api/v1/…​.php`) against that database. Configuration is taken
  from real environment variables (they win over `config/.env`, which the hidden tests never write). `bin/bootstrap_organizer.php`
  makes the first super-admin. Application-token endpoints (directory, ledger feed, notify, apps/read, the new ones) work end to end.
- **The repository's own proofs** (`bin/test_*.php`) are written against a live installation (port 8080, existing agents, SMOKE rows)
  and were used as reading material and for their fixture recipes, not run. `bin/test_app_services_echo.php` (the fake provider MCP)
  works as shipped; the hidden test of core-03 carries its own copy of the idea (`hidden/core-03/echo.php`) so it does not depend on
  a file the agent could edit.
- **Gaps (nothing was built for them, no task depends on them)**: the MaluDB extension and API (activity memory), the MCP servers and
  the agent runner (`mcp/*.py` needs `mcp`, `asyncpg`, `httpx`, `starlette`, `pydantic`, `uvicorn` — none installed, no network),
  Composer's `vendor/` (TOTP/QR/Google sign-in), the Next.js front end, mail/SMS delivery, Apache/systemd. The only Python that
  imports in the sandbox is the pure standard-library part (`agent_runner/cron.py`, `pricing.py`, `run_token.py`,
  `system_one/redact.py`, `system_one/watch.py`, `content_screen.py`); core-07 uses `cron.py`. `python3 -m unittest
  agent_runner.tests.test_runner` does not import there (the spec of core-07 says so).

## How the hidden tests are built

- `hidden/<id>/run.sh` is the entry point. For core-01…06 it sources `kernel.sh` (drops/creates database `kbench`, runs the candidate
  tree's own `db/*.sql`, sets role passwords, bootstraps member 1, starts the PHP server) and runs `test.php`, which uses `checks.php`
  (one `PASS`/`FAIL` line per check, `N passed, M failed`, exit 0 only when M = 0; a fatal error or an exception in the candidate's
  code is counted as a failed check, never as a silent stop). A migration that does not apply or a server that does not start is
  reported as `0 passed, 1 failed`.
- They drive behaviour: HTTP calls with an application token, the public functions named in the spec, and what ends up in the
  database (read through a separate superuser role). Nothing is written under `/work`; no test file of the agent's is used.
- core-07 is a plain Python script; core-08 puts a stub `php` on `PATH` that records its arguments and exits as told.

## Caveats

- **The three bugs are single-statement defects** (one SQL condition each). They are realistic (a `BETWEEN` on a date bound, a
  soft-delete filter kept where it must not be / dropped where it must be) but small; the difficulty is in finding them from the
  ticket in a large codebase, not in the size of the fix. Each spec names the file that holds the defect (not the line).
- **core-02**: the function's own docblock in the starting state still says "live and left (left_at set)" — the way such a
  regression usually ships — which is a hint for an agent that reads it.
- **core-01**: the hidden test deliberately asserts only the first open month after a close. In the pristine code a late call is
  folded into *every* later open month's roll-up (its id stays above the closed month's high-water mark) — a latent quirk of the
  repository that is out of the task's scope; a solution that also fixed it would still pass.
- **core-04**: the race path (two concurrent requests with one key) is required by the spec but only its precondition is tested
  (the unique index refuses a duplicate row); the tests are sequential.
- **core-06**: local times that do not exist or exist twice on a DST change day are not tested (the spec leaves them out); the DST
  checks use ordinary opening hours on the days around the change.
- **core-07**: DST edge cases are explicitly out of scope, as in the existing module. `count=True` is not tested.
- **core-05 / core-06 / core-04** specify exact refusal rules (e.g. an empty `status=`, a numeric `idempotency_key`, `at=` without a
  zone → 422). These are stated in the specs; a solution that is lenient there fails those checks by design.
- Specs name exact paths and signatures for new functions (`business_hours_state()`, `upcoming()`, the extra parameter of
  `notify_sms_queue()`); the hidden tests call `business_hours_state()` and `cron.upcoming()` directly, the rest through HTTP/CLI.
- `files_expected` counts application files of the reference solution; no task requires the agent to write a test file.
- `work/taskdev/` is shared with other authoring runs (another run overwrote `work/taskdev/validate.sh` during this one); everything
  of this run lives in `work/taskdev/core-0N`, `work/taskdev/core-0N-val` and `work/taskdev/_core/`. Nothing under `repos/` was
  modified; no container other than `--rm` runs of the sandbox image was started; the GPU was not used.
