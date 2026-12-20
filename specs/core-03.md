# Task: an application can still read another's per-site data at a site that is no longer served

Repository: MaluDB Business OS kernel (vanilla PHP 8.3, `declare(strict_types=1)`, plain functions, PDO on PostgreSQL 17, no framework). You are in the repository root.

## The ticket

> **Security — cross-application read outlives the site it was allowed for.**
> Help Desk reads Reservations' shared tool `covers_by_service` through the kernel (`POST /api/v1/apps/read.php`, K7). The tool is
> **per site**: the kernel lets the read through only at a site that *both* applications serve, and hands Reservations its own
> scope id for that site.
> Last week a super-admin removed the Market site from Reservations (the restaurant there closed). Help Desk's nightly job still
> gets `200` and data for Market. The same happens the other way round: after Help Desk itself was taken off a site, its token
> still reads Reservations' covers for that site. Expected in both cases: `403 not_at_location`, and the provider is not called.
> Sites that an application never served are refused correctly; so is a read with no approved connection. Only sites that were
> served once and then removed slip through.

## What correct behaviour is (docs/build-specs/kernel-app-services.md; db/141, db/161)

- An application's sites are rows of `application_scopes`. A site is never deleted from an application: removing it sets
  `removed_at` (and `removed_by`); serving the same site again later inserts a **new** row with a new id.
- For a share marked `scoped`, `application_read()` requires `location_id` and a site that the consumer **and** the provider
  both serve **now**. If either does not: `403` with code `not_at_location`, the refusal is logged (`application.read`, outcome
  `not_at_location`), and the provider's MCP endpoint is never contacted.
- When both serve the site, the provider receives `scope_id` = the id of **its own live** scope row for that site (never a
  removed row's id, never the consumer's).
- The order of the checks stays: tool shared → people restriction → approved connection → (per-site) the site → the call.
- Unscoped shares are unaffected by sites.

## Where to look

- `app/features/applications/services.php` — K6 (texts) and K7 (`application_read()`); the defect is in this file.
- `html/api/v1/apps/read.php` — the endpoint; `app/features/applications/roles.php` — `mcp_call_tool_as_kernel()`, the call to the provider.
- `db/141_scoped_applications.sql` — `application_scopes` and its triggers, for reference.

## Constraints

- Fix the defect where it is. Do not change signatures, the refusal codes/statuses (`not_shared`, `people_restricted`,
  `no_connection`, `not_at_location`, `invalid`, `provider_failed`) or what is logged.
- No migration. Do not change how a scope is removed.
- Edit only `app/features/applications/services.php`.

## Checking your work

A scratch kernel (about ten seconds), the API under PHP's built-in server, and the repository's own fake provider:

```bash
sudo -n -u postgres psql -qc "CREATE DATABASE scratch"
for f in db/*.sql; do sudo -n -u postgres psql -q -v ON_ERROR_STOP=1 -d scratch -f "$f" >/dev/null || { echo "FAILED $f"; break; }; done
sudo -n -u postgres psql -qc "ALTER ROLE app_rw PASSWORD 'pw'"
export DB_NAME=scratch DB_PASSWORD=pw ACTION_TOKEN_KEY=0123456789abcdef0123456789abcdef01234567
php bin/bootstrap_organizer.php --email owner@example.test --name Owner --password 'a-long-password-1'   # member 1, a super-admin
(cd html && php -S 127.0.0.1:8089 >/tmp/php.log 2>&1 &)
php -S 127.0.0.1:8097 bin/test_app_services_echo.php >/dev/null 2>&1 &     # a provider that echoes the call it receives
```

Fixtures as postgres (`sudo -n -u postgres psql -d scratch`): two `applications` rows with `scope_kind = 'location'` and `status = 'active'`
(see the column list `bin/test_app_switcher.php` uses), an application token for the consumer
(`mcp_access_tokens`: `scope = 'application'`, `application_id`, `member_id = 1`, `token_hash = encode(digest('<raw token>', 'sha256'), 'hex')`),
an `application_endpoints` row for the provider (`kind = 'mcp'`, `url = 'http://127.0.0.1:8097/mcp'`), an `application_shares` row
(`scoped = true`), an approved `application_connections` row (`approved_by = 1, approved_at = now()`), a `locations` row of
`kind = 'site'`, and an `application_scopes` row per application for that site (`added_by = 1`). Then:

```bash
curl -s -X POST http://127.0.0.1:8089/api/v1/apps/read.php -H 'Authorization: Bearer <raw token>' -H 'Content-Type: application/json' \
  -d '{"provider":"<provider key>","tool":"<tool>","arguments":{},"location_id":<site id>}'
```

Remove a scope with `UPDATE application_scopes SET removed_at = now(), removed_by = 1 WHERE id = …` and ask again.

## Done when

- A per-site read at a site that the consumer or the provider (or both) no longer serves answers `403 not_at_location` without
  calling the provider; once the site is served again (a new scope row) the read works and the provider gets its live scope id.
- Everything else about K7 behaves as before.

Finish with a three-line summary: the cause, the fix, how you checked it.
