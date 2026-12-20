# Task: late ledger calls dated on a closed month's last day go missing from the statement

Repository: MaluDB Business OS kernel (vanilla PHP 8.3, `declare(strict_types=1)`, plain functions, PDO on PostgreSQL 17, no framework). You are in the repository root.

## The ticket

> **Accounting application — statement totals drift below the prompt ledger.**
> The accounting application pulls each month's statement from the kernel (`GET /api/v1/ledger/periods.php?period=YYYY-MM`) and
> reconciles the sum of all statements against the prompt ledger. Since we started closing months the statements come up short.
> Every missing call we traced has the same shape: it was written to `prompt_ledger` **after** its month was closed (a run that
> finished late, a provider that reported usage late) and it is **dated on the last day of that closed month**. Late calls dated
> earlier in the closed month show up correctly in the next open month's statement, flagged as late; these do not show up anywhere —
> not in the closed month (correct: a closed statement never changes) and not in the open month (wrong). A late call stamped at
> exactly 00:00:00 UTC on that last day *is* picked up, anything later on that day is not.
> Seen for January (31 days), June (30 days) and February in a leap year.

## What correct behaviour is (docs/build-specs/kernel-ledger-statement.md, "Late calls")

- Each calendar month (UTC) the prompt ledger rolls up into `ai_usage_postings`: one line per provider × model × department × agent × application × currency.
- An **open** month is recomputed on demand (`rollup_ai_period()`); a super-admin **closes** a past month (`close_ai_period()`), which records
  `ai_periods.ledger_high_water` — the highest `prompt_ledger.id` at that moment. A closed month's lines never change, and rolling it up again is refused.
- A ledger row **dated anywhere inside a closed month** — from its first instant up to, but not including, the first instant of the next month —
  whose id is above that month's high-water mark is a **late call**. The roll-up of a later open month counts it there: it adds to the line's
  `call_count`, tokens and `amount`, is counted in `late_calls`, and the line's `note` says it includes late calls.
- A row that was already counted when its month closed (id at or below the high-water mark) is never a late call.

## Where to look

- `app/features/aiops/statements.php` — the roll-up, the close, the export document. The defect is in this file.
- `db/137_ai_periods.sql` — the tables (`ai_periods`, `ai_usage_postings`), for reference only.
- Callers you must not break: `html/ai/spend/rollup.php`, `html/ai/spend/close.php`, `html/api/v1/ledger/periods.php`.

## Constraints

- Fix the defect where it is; do not change function names, signatures or return shapes (`rollup_ai_period()` returns
  `['lines' => int, 'calls' => int, 'late_calls' => int]`), and do not change the export document's fields.
- No schema change is needed and none is wanted (repo rule: "Schema changes are numbered migrations in `db/`" — this task has none).
- Keep the rest of the statement's behaviour exactly as it is: the open month's own calls, amounts rounded to four decimals,
  one line per currency, a closed month refusing a roll-up.
- Edit only `app/features/aiops/statements.php`.

## Checking your work

A scratch kernel takes about ten seconds to build:

```bash
sudo -n -u postgres psql -qc "CREATE DATABASE scratch"
for f in db/*.sql; do sudo -n -u postgres psql -q -v ON_ERROR_STOP=1 -d scratch -f "$f" >/dev/null || { echo "FAILED $f"; break; }; done
sudo -n -u postgres psql -qc "ALTER ROLE app_rw PASSWORD 'pw'"
export DB_NAME=scratch DB_PASSWORD=pw ACTION_TOKEN_KEY=0123456789abcdef0123456789abcdef01234567
php bin/bootstrap_organizer.php --email owner@example.test --name Owner --password 'a-long-password-1'   # member 1, a super-admin
```

Then, in a throw-away PHP CLI script (do not commit it): `require 'app/bootstrap.php'; require 'app/features/aiops/statements.php';`,
`$pdo = db(); $_SESSION['member_id'] = 1; db_apply_context($pdo);` — insert a few `prompt_ledger` rows for a past month as postgres
(`acting_member_id` 1, `harness` 'hermes', `provider` 'deepseek', `provider_model_id`, `request_id`, `status` 'ok', `cost`, an explicit
`occurred_at`), call `close_ai_period($pdo, '2025-01-01', '2025-01-31', 1, null)`, insert more rows dated in that closed month
(include its last day, at several times of day), call `rollup_ai_period($pdo, '2025-02-01', '2025-02-28')` and compare
`calls`, `late_calls` and the amounts in `ai_usage_postings` with what you inserted.

## Done when

- A late call dated at any time on the last day of a closed month is counted, with its tokens and amount, in the next open month's
  roll-up and reported in `late_calls` — for months of 28, 29, 30 and 31 days.
- Everything else about the roll-up, the close and the export behaves as before.

Finish with a three-line summary: the cause, the fix, how you checked it.
