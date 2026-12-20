# Task: the directory change feed never tells an application that someone left a department

Repository: MaluDB Business OS kernel (vanilla PHP 8.3, `declare(strict_types=1)`, plain functions, PDO on PostgreSQL 17, no framework). You are in the repository root.

## The ticket

> **HR application — people stay in departments they have left.**
> HR keeps a mirror of the kernel's directory and refreshes it every minute from the change feed
> (`GET /api/v1/directory/changes.php?since=<cursor>`, bearer = the application's token). When a person is removed from a
> department — from HR itself (`DELETE /api/v1/directory/memberships.php`) or on a kernel screen — HR's mirror keeps
> showing them in that department. Their manager still sees them on the team, approvals still route to them.
> A **full** refresh (the feed without `since`) puts it right: the membership is simply not listed, and HR rebuilds its mirror.
> But the incremental feed never mentions the departure. New memberships and a changed admin flag *do* come through the
> incremental feed; a member being suspended comes through too. Only departures are lost.

## What correct behaviour is (docs/build-specs/kernel-directory-api.md; the header of `html/api/v1/directory/changes.php`)

- Rows in the feed are **current state, not events**: "a member row carries its status, a membership its `left_at`, a department its
  `archived_at` — the mirror upserts and needs no history."
- A department membership is never erased: leaving sets `department_members.left_at` (and `updated_at` moves, by trigger).
- **With `since`**: `memberships` holds every membership row that changed after the cursor — joined, admin/primary flag changed,
  **or ended** — and an ended one is delivered with its `left_at` set, so the mirror can remove it. A person who leaves and
  rejoins within one interval yields both rows: the ended membership and the new live one.
- **Without `since`** (a full answer) and on `GET /api/v1/directory/memberships.php`: live memberships only (`left_at` null) — unchanged.
- The row shape stays `{member_id, department_id, is_admin, is_primary, joined_at, left_at}` with UTC timestamps as the feed already writes them.

## Where to look

- `app/api/directory.php` — the functions behind every directory endpoint (the feed's parts are `directory_members()`,
  `directory_departments()`, `directory_memberships()`, `directory_deleted_departments()`, `directory_scopes()`, `directory_access()`).
- `html/api/v1/directory/changes.php`, `html/api/v1/directory/memberships.php` — the endpoints.
- `app/features/team/queries.php` — how a membership is added and ended (`add_department_member()`, `remove_department_member()`).

## Constraints

- Do not change the feed's schema (`os.directory-changes/1`), its keys, the cursor handling (`since`, `next`, the ten-second overlap)
  or any function signature. Members, departments, deleted departments, scopes and access must come out exactly as they do now.
- No migration: the data is already right in the database; only what the feed reads is wrong.
- Repo rule for this API: rows go out through the whitelist row functions (`directory_membership_row()` etc.) — "never the members row",
  never raw rows.
- Keep the change as small as the defect.

## Checking your work

A scratch kernel takes about ten seconds to build, and the API runs under PHP's built-in server:

```bash
sudo -n -u postgres psql -qc "CREATE DATABASE scratch"
for f in db/*.sql; do sudo -n -u postgres psql -q -v ON_ERROR_STOP=1 -d scratch -f "$f" >/dev/null || { echo "FAILED $f"; break; }; done
sudo -n -u postgres psql -qc "ALTER ROLE app_rw PASSWORD 'pw'"
export DB_NAME=scratch DB_PASSWORD=pw ACTION_TOKEN_KEY=0123456789abcdef0123456789abcdef01234567
php bin/bootstrap_organizer.php --email owner@example.test --name Owner --password 'a-long-password-1'   # member 1, a super-admin
(cd html && php -S 127.0.0.1:8089 >/tmp/php.log 2>&1 &)
```

An application and its token, as postgres (the token is stored as its sha256):

```sql
INSERT INTO applications (name, app_key, category, description, is_self_hosted, url, criticality, status, scope_kind, sso_path, directory_writes, created_by)
VALUES ('HR', 'hr', 'other', 'x', true, 'http://hr.invalid', 'low', 'active', 'none', '/sso', true, 1);
INSERT INTO mcp_access_tokens (member_id, label, token_hash, scope, application_id)
VALUES (1, 'scratch', encode(digest('osapp_scratch', 'sha256'), 'hex'), 'application', (SELECT id FROM applications WHERE app_key = 'hr'));
```

Then `curl -H 'Authorization: Bearer osapp_scratch' 'http://127.0.0.1:8089/api/v1/directory/changes.php'` (note the `.php`), add a member row
and memberships (`POST /api/v1/directory/memberships.php` with `X-Acting-Member: 1` and a JSON body `{"member_id":…,"department_id":…}`),
note a timestamp, remove one (`DELETE`, same body), and ask the feed `?since=<that timestamp>`.

## Done when

- After a membership ends, the feed asked with a cursor from before the departure lists that membership with `left_at` set — whether the
  departure was made through the directory API or directly by the kernel.
- A full feed and `GET memberships.php` still list live memberships only; everything else in the feed is unchanged.

Finish with a three-line summary: the cause, the fix, how you checked it.
