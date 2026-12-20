# gl-01 … gl-08 — authoring report (repository `maludb-os-gl`)

Authored 2026-11-22 against pristine HEAD `a040d76`. Nothing under `repos/` was modified. All eight tasks validate
(a) fail on the starting state, (b) pass with the reference patch, (c) pass again — in the sandbox image
`maluos-agent-sandbox:1`, each run from a fresh clone (`git clone` → `git apply base.patch` + commit → `git apply
reference.patch`).

## The tasks

| id | kind | summary | files (reference) | hidden checks | (a) start state | (b) + reference | (c) repeat |
|---|---|---|---|---|---|---|---|
| gl-01 | bugfix (PL/pgSQL) | The receipt-application guard trigger forgets applied credit notes, so a credited invoice can be overpaid (negative balance due). Fix = new migration replacing the trigger function. | 1 (`db/021_…sql`) | 22 | FAIL: 15 passed, 7 failed | 22 passed, 0 failed | 22 passed, 0 failed |
| gl-02 | bugfix (SQL) | `gl_account_activity` runs an expense account's running balance with the wrong sign (window sum treats only assets as debit-normal). Fix = new migration. | 1 (`db/021_…sql`) | 23 | FAIL: 11 passed, 12 failed | 23 passed, 0 failed | 23 passed, 0 failed |
| gl-03 | bugfix (PHP) | The cents conversion in the PHP money helpers loses the sign of amounts between −1.00 and 0, corrupting P&L subtotals, variances, balance-sheet totals and the customer statement. | 1 (`app/money_math.php`) | 25 | FAIL: 8 passed, 17 failed | 25 passed, 0 failed | 25 passed, 0 failed |
| gl-04 | feature | Chart roll-up: recursive SQL function `gl_account_rollup(date)` (migration) + PHP query + JSON keys on the account screens + a line on the account card. | 4 | 35 | FAIL: 5 passed, 30 failed | 35 passed, 0 failed | 35 passed, 0 failed |
| gl-05 | feature | Customer credit limit: column + PL/pgSQL trigger refusing the draft→issued step over the limit + `mcp_customers` columns (migration); save handler, write/query/present functions, form field. | 7 (6 required) | 43 | FAIL: 15 passed, 31 failed | 43 passed, 0 failed | 43 passed, 0 failed |
| gl-06 | feature (HTMX) | Period movement by account: SQL function `gl_period_movement(bigint)` (migration), PHP query with totals, a fragment endpoint + partial that the period page loads with `hx-get`/`hx-trigger="load"` and that re-loads itself from its type filter. | 5 | 38 | FAIL: 5 passed, 33 failed | 38 passed, 0 failed | 38 passed, 0 failed |
| gl-07 | feature | "Unapplied credits": security-barrier view `mcp_unapplied_credits` (migration), PHP query with per-currency totals, generic-table presenter, new report slug (JSON, HTML, CSV). | 6 (4 required) | 28 | FAIL: 4 passed, 24 failed | 28 passed, 0 failed | 28 passed, 0 failed |
| gl-08 | large-feature | Budgets slice: table + guard trigger + `mcp_budgets` view + `gl_budget_vs_actual()` (migration), feature queries, screen `/budgets/`, action `budget_save` (rights, CSRF, field errors, activity log), menu item, action-manifest rows and the regenerated registry. | 8 | 60 | FAIL: 6 passed, 56 failed | 60 passed, 0 failed | 60 passed, 0 failed |

Mix as required: 3 bug fixes (2 in SQL/PL/pgSQL, 1 in PHP); 4 small-to-medium features, all four with a numbered additive
migration (function / trigger / view) plus the PHP that uses it, one of them (gl-06) an HTMX fragment + partial; 1 larger
slice (8 files). Hidden-test runtime is 5–12 s per task.

## Deliverables

- `specs/gl-0N.md`, `tasks/gl-0N/{task.json,reference.patch[,base.patch]}`, `hidden/gl-0N/run.sh` (+ `checks.php`,
  `unit.php` for gl-03, `registry.php` for gl-08, `migrations.sha256`, and a self-contained `kit/`).
- Dev clones with the reference applied are left at `work/taskdev/gl-0N`; my tooling (validate/mkclone scripts, the
  master copy of the kit, the validation logs `final-validation.txt` and `gl-0N-{a,b,c}.log`) is in `work/taskdev/_gl/`.

## How the hidden tests work

`bash /hidden/run.sh` waits for PostgreSQL, drops/creates the scratch database `gl_hidden`, applies the candidate's
`db/0*.sql` in order as postgres (as the repo's `tests/setup_dev.sh` does), gives the three cluster roles a password and
exports the application's environment. Checks are PHP scripts that reach the database **as the application's writer role
`gl_rw` with `app.member_id` set** (so a missing GRANT fails, as it would in production) and — for every task except
gl-01 — the application itself over HTTP: `php -S` on :8391 with a copy of the repo's router, a fake kernel on :8392,
members signed on through the real `/sso` hand-off (JSON screens, HTML pages/fragments, POSTed actions with CSRF).
Nothing from the candidate's `tests/` directory is used; the kit carries its own copies of the router, the fake kernel
and the directory fixture. Each check prints `ok   …` or `FAIL …`; the last line is `N passed, M failed`; exit 0 only if
M = 0 (a check script that dies early counts as one failure).

## Caveats and deviations (please read)

1. **A migration-immutability check is part of seven hidden tests** (all but gl-03): `db/001`–`db/020` must be
   byte-identical to the starting state (sha256). This enforces the repo's own rule "never modify a migration, add one",
   which every spec quotes and for which every spec names the exact new file. Consequence: a bug fix made by editing
   `db/010`/`db/015` in place scores 1 failed even if the behaviour is right. This is one implementation-shaped check,
   deliberately kept; delete the `kit_check_migrations_untouched` line in `hidden/gl-0N/run.sh` if you want pure
   behaviour.
2. **gl-08 checks two repo conventions besides behaviour**: `php bin/build_action_registry.php --check` and
   `php bin/sync_approvals.php --check` must pass, and the registry must contain the screen `budgets` and the action
   `budget_save` (the spec gives the exact manifest rows). These use the candidate's own `bin/` scripts.
3. **Some checks pin exact element ids / JSON keys / URLs** (e.g. `#period-movement-row-{id}`, `data.totals.net`,
   `hx-get="/periods/movement.php?id=…"`). All of them are stated explicitly in the specs; markup beyond those ids is
   free. Spec examples use different figures from the hidden fixtures.
4. **gl-02's bug is also caught by one check of the repo's own slice-1 chart proof** ("the activity for March … running
   balance ends at 350.00"); the spec tells the agent so. The starting states of gl-01 and gl-03 pass every repo proof I
   ran (phase 0: 15/15 incl. the 151-check schema proof; slice 1 chart/json/fiscal; slice 3 statements/reports/filters/
   compare; slice 4 receipts/credits/invoices; slice 5 bills/payments), i.e. those two bugs are not detected by the
   existing suite; gl-02's starting state passes all of those except that one check.
5. **First bug idea dropped — and a real pre-existing bug found.** I first planned "re-closing a reopened fiscal year
   double-counts". In pristine HEAD re-closing a reopened year does not work at all: `gl_year_close()` inserts a second
   entry with `source_type = 'fiscal_year'`, `source_id = <year>` while the first closing entry (status `reversed`, not
   `void`) still occupies the partial unique index `journal_entries_source_live`, so the second close dies with a
   duplicate-key error. Since the bug must be one I introduce, I replaced the task (gl-01 is now the receipt/credit
   guard). The pre-existing defect is not used by any task; it may be worth a ticket in the GL repo.
6. **Image gaps (nothing rebuilt or altered):** the repo's browser proofs (`tests/phase*/**/browser.mjs`,
   `scripts/prove-picker.sh`) need Playwright + Chromium from the kernel's `web/node_modules`, which the image does not
   have; the MCP servers need a Python venv (`mcp/requirements.txt`) that is not installed. No task needs either. The
   repo's dev-database setup (`tests/setup_dev.sh`), the phase-0 proof (15 ok, schema 151 ok) and the HTTP proofs of
   slices 1, 3, 4 and 5 (non-browser parts) run in the image as shipped.
7. **A proof-ordering quirk in the repo:** `PROOFS="fiscal rights" bash tests/phase3/slice1/run.sh` fails on pristine
   HEAD (the `rights` proof expects a database without FY2026); each proof passes on its own. Specs therefore name single
   proofs only.
8. **Clock:** fixtures are dated 2026–2027. Checks pass explicit dates wherever a default of "today" could matter; the
   two that rely on "today" (gl-04's `/accounts/{id}` JSON and the function's default argument) only need the sandbox
   clock to be on or after 2026-04-02, which holds from the authoring date onward.
9. **Shared work directory:** other authoring agents were using `work/taskdev/` at the same time (`core-*`, `hd-*`,
   `probe`); I touched only `gl-*` and `_gl/` there. No container other than my own short-lived `docker run --rm`
   sandboxes was started or stopped; `flashnext` was left alone; no GPU use.
10. **Size notes:** gl-05's reference touches 7 files (one optional) and gl-07's 6 (two optional) — at the upper edge of
    "1–5 files"; gl-08 is 8 files (one generated). `files_expected` in each `task.json` counts the required ones.
