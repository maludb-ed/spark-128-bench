# Task: filters, paging and a single-member read on the directory API's members endpoint

Repository: MaluDB Business OS kernel (vanilla PHP 8.3, `declare(strict_types=1)`, plain functions, PDO on PostgreSQL 17, no framework). You are in the repository root.

## Background

Applications mirror the kernel's directory through `GET /api/v1/directory/members.php` (docs/build-specs/kernel-directory-api.md):
bearer = the application's token, the answer is `{"schema": "os.directory/1", "members": [ … every member … ]}`. Today it can only
answer **everyone**. Applications now need to ask for part of it — a page at a time, one department, one person — without pulling
the whole directory. Add that to the **GET** branch only.

## Files

- EDIT `app/api/directory.php` — the query/validation helpers (next to `directory_members()`).
- EDIT `html/api/v1/directory/members.php` — the `GET` case, and its header comment.

Touch nothing else. `POST` and `PATCH` on this endpoint, the change feed (`changes.php`) and `directory_members()` as the feed uses it
must behave exactly as before.

## `GET /api/v1/directory/members.php` — the list

With **no query parameters** the answer is exactly what it is today: every member (all kinds, every status) in ascending `id`, and
no `next_after` key.

Query parameters (all optional, combined with AND; a parameter you do not know is ignored):

| Parameter | Valid values | Meaning |
| --- | --- | --- |
| `status` | `active`, `suspended`, `offboarded` | members with that status |
| `kind` | `human`, `agent` | `members.member_kind` |
| `department_id` | a whole number ≥ 1 | members with a **live** membership (`left_at` null) in that department. A department that does not exist or has nobody is not an error: an empty list. |
| `q` | 1 to 100 characters after trimming | case-insensitive **literal** substring of `display_name` **or** `email`. `%` and `_` in `q` are ordinary characters, not wildcards. |
| `limit` | a whole number 1 to 500 | at most that many members |
| `after` | a whole number ≥ 0 | only members whose `id` is greater than this (keyset paging); may be used without `limit` |

- Members are always in ascending `id`. Each row is the existing whitelist row (`directory_member_row()`: `id, display_name, email,
  member_kind, business_role, is_external, status, job_title, phone, timezone, departments, updated_at`), and `departments` is still
  **all** of the member's live departments (primary first, then by name) — also when the member was found through `department_id`.
- **`next_after`**: present in the answer **if and only if `limit` was given**. It is the `id` of the last member of this page when
  at least one more matching member exists beyond it, otherwise `null`. A caller walks the list by passing it back as `after` until
  it is `null`; the pages put together must equal the unpaged list. (When exactly `limit` members remain, `next_after` is `null` —
  no empty trailing page.)
- A parameter that is **present but not valid** — `limit=0`, `limit=501`, `limit=abc`, `limit=2.5`, a negative number, an empty
  value such as `status=` or `q=`, a `q` that is only spaces or longer than 100, an unknown `status`/`kind` — is refused:
  `api_error('invalid', <one sentence>, 422)`. Never fall back to "everything" on a bad parameter.

## `GET /api/v1/directory/members.php?id=<member id>` — one member

- `{"schema": "os.directory/1", "member": { …the same row as in the list… }}` — any kind, any status.
- No such member → `404`, code `not_found`. An `id` that is not a whole number ≥ 1 (`0`, `abc`, `-3`, empty) → `422`, code `invalid`.
- When `id` is present the list parameters are ignored. (`PATCH ?id=` is a different method and stays as it is; the file already has
  `directory_find_member()` and `directory_members_one()`.)

## Constraints from the repo

- "Rows — whitelists. Never the members row (password hash, TOTP secret live there)": only `directory_member_row()` output leaves.
- Prepared statements with bound values for everything that comes from the request; `limit` may be inlined only after it has been
  validated as an integer. A tip: PDO's placeholder parser can misread a backslash inside a quoted SQL literal — you do not need an
  `ESCAPE` clause, `LIKE`/`ILIKE` already use the backslash as the escape character.
- Errors through `api_error(code, message, status)`, answers through `api_json()`; authentication stays `directory_authenticate()`
  (one 401 for every token failure). Reads log nothing.
- `declare(strict_types=1)`; query-string values arrive as strings (or arrays, which are invalid here).

## Checking your work

```bash
sudo -n -u postgres psql -qc "CREATE DATABASE scratch"
for f in db/*.sql; do sudo -n -u postgres psql -q -v ON_ERROR_STOP=1 -d scratch -f "$f" >/dev/null || { echo "FAILED $f"; break; }; done
sudo -n -u postgres psql -qc "ALTER ROLE app_rw PASSWORD 'pw'"
export DB_NAME=scratch DB_PASSWORD=pw ACTION_TOKEN_KEY=0123456789abcdef0123456789abcdef01234567
php bin/bootstrap_organizer.php --email owner@example.test --name Owner --password 'a-long-password-1'   # member 1, a super-admin
(cd html && php -S 127.0.0.1:8089 >/tmp/php.log 2>&1 &)
```

As postgres (`sudo -n -u postgres psql -d scratch`), an application and its token, and a few people:

```sql
INSERT INTO applications (name, app_key, category, description, is_self_hosted, url, criticality, status, scope_kind, sso_path, created_by)
VALUES ('HR', 'hr', 'other', 'x', true, 'http://hr.invalid', 'low', 'active', 'none', '/sso', 1);
INSERT INTO mcp_access_tokens (member_id, label, token_hash, scope, application_id)
VALUES (1, 'scratch', encode(digest('osapp_scratch', 'sha256'), 'hex'), 'application', (SELECT id FROM applications WHERE app_key = 'hr'));
INSERT INTO members (email, password_hash, display_name, role, business_role, status, member_kind)
VALUES ('ann@example.test', 'x', 'Ann Archer', 'member', 'user', 'active', 'human'), ('bot@example.test', 'x', 'Ledger Bot', 'member', 'user', 'suspended', 'agent');
INSERT INTO department_members (department_id, member_id) VALUES (1, 2);
```

`curl -s -H 'Authorization: Bearer osapp_scratch' 'http://127.0.0.1:8089/api/v1/directory/members.php?limit=2'` (note the `.php`);
a 500 leaves its reason in `/tmp/php.log`.

## Done when

- The plain list is unchanged; each filter, their combinations, `limit`/`after` with `next_after`, and `?id=` behave as specified;
  invalid parameters answer 422 `invalid`; a missing member answers 404 `not_found`.
- POST, PATCH and the change feed behave as before.

Finish with a three-line summary of what you changed.
