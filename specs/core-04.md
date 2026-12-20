# Task: idempotency keys for application texts (K6) — a retry must not text the member twice

Repository: MaluDB Business OS kernel (vanilla PHP 8.3, `declare(strict_types=1)`, plain functions, PDO on PostgreSQL 17, no framework). You are in the repository root.

## Background

An application asks the kernel to text a member: `POST /api/v1/notify/sms.php` with `{member_id, text, reference?}` and its application
token (docs/build-specs/kernel-app-services.md, "K6"). The kernel checks, queues a row in `application_notifications`, logs
`application.notify`, and answers `202 {"notification": {"id", "status": "queued", "created_at"}}`. When the application's HTTP call
times out it retries — and today the member gets the same text twice. Add an **idempotency key**.

## Files

- CREATE `db/198_notify_idempotency.sql` — the migration (the highest existing one is `db/197_…`).
- EDIT `app/features/applications/services.php` — `notify_sms_queue()` and whatever helper you add beside it.
- EDIT `html/api/v1/notify/sms.php` — read the key from the request and pass it on.

Touch nothing else (you may add a short paragraph to `docs/build-specs/kernel-app-services.md`; it is not required).

## The migration

- `application_notifications` gains a nullable column **`idempotency_key text`** (NULL = the request carried none).
- The database itself must refuse a second row with the same key for the same application — two retries can race — so add a
  **unique index on `(application_id, idempotency_key)` that only covers rows where the key is not NULL**. Rows without a key stay
  unconstrained; two different applications may use the same key.
- Repo rules for migrations: "Schema changes are numbered migrations in `db/`, run in order as postgres"; "Migrations are additive".
  Wrap it in `BEGIN; … COMMIT;` like its neighbours, start with a comment header saying what and why. It will be run exactly as
  `sudo -u postgres psql -v ON_ERROR_STOP=1 -d <db> -f db/198_notify_idempotency.sql` after all the others; `app_rw` already has DML
  on the table (no grant needed for a new column).

## Behaviour

**Where the key comes from.** The JSON body field `idempotency_key`; if the body has none, the request header `Idempotency-Key`.
When both are present the body's wins. No key at all → everything behaves exactly as today.

**What a valid key is.** A string of 1 to 64 characters from `A–Z a–z 0–9 _ . : -`. Anything else that is present — an empty string,
other characters, longer, or a JSON value that is not a string (e.g. a number) — is `422` with code `invalid`, and nothing is queued.

**Signature.** `notify_sms_queue(PDO $pdo, array $app, int $memberId, string $text, ?string $reference, ?string $idempotencyKey = null): array`
— still answering `[HTTP status, payload]`; the endpoint keeps turning a status ≥ 400 into `api_error($payload['code'], $payload['message'], $status)`
and anything else into `api_json($payload, $status)`.

**Order of the checks.**
1. The existing input checks (text 1–480 characters after whitespace is collapsed, reference ≤ 120) and the key's validity → `422 invalid`.
2. **Replay lookup** — only when a key was given: does this application already have a notification with this key?
   - Yes, and it was for the **same member** and the **same text** (compare the text after the same whitespace normalisation the function
     already applies; `reference` is *not* compared) → answer **`200`** with
     `{"notification": {"id": <the original id>, "status": <its status NOW: queued | sent | failed>, "created_at": …}, "replayed": true}`.
     Nothing is inserted, nothing is written to the activity log, and it does not count towards the daily limits.
     This answer is given **before** every later check: a repeat is answered even if, since the first request, the member opted out,
     the business lost its notification number, or the daily limit was reached.
   - Yes, but for a different member or a different text → **`409`** with code **`idempotency_conflict`**; nothing is queued.
   - No → carry on.
3. All the existing checks in their existing order (`no_sender` 503, `not_held`, `no_verified_phone`, `opted_out`, `rate_limited` — 422).
   A request refused here does **not** use the key up: the same key can be sent again later and, if it then passes, is queued.
4. Insert the row **with the key**, log `application.notify` as today, answer `202` exactly as today (no `replayed`, or `replayed: false`).
   If the insert hits the unique index because a concurrent request with the same key got there first, answer as in step 2 instead of failing.

Keys are per application: the same key from another application is unrelated. `GET /api/v1/notify/sms.php?id=` is unchanged.

## Constraints from the repo

- `declare(strict_types=1)`, plain functions, prepared statements only (never interpolate request data into SQL).
- Errors go out through `api_error(code, message, status)`; successes through `api_json()`. Never echo exception text or SQL.
- "Every state-changing handler … `log_activity()`" — keep the one `application.notify` entry per queued text; a replay or a conflict
  changes nothing, so it logs nothing. The activity log never carries the text.

## Checking your work

```bash
sudo -n -u postgres psql -qc "CREATE DATABASE scratch"
for f in db/*.sql; do sudo -n -u postgres psql -q -v ON_ERROR_STOP=1 -d scratch -f "$f" >/dev/null || { echo "FAILED $f"; break; }; done
sudo -n -u postgres psql -qc "ALTER ROLE app_rw PASSWORD 'pw'"
export DB_NAME=scratch DB_PASSWORD=pw ACTION_TOKEN_KEY=0123456789abcdef0123456789abcdef01234567 SECRETS_KEY=$(printf 'b%.0s' {1..64})
php bin/bootstrap_organizer.php --email owner@example.test --name Owner --password 'a-long-password-1'   # member 1, a super-admin
(cd html && php -S 127.0.0.1:8089 >/tmp/php.log 2>&1 &)
```

Fixtures (see how `bin/test_app_services.php` makes them, the "K6" block): an `applications` row and its token
(`mcp_access_tokens`: `scope = 'application'`, `application_id`, `member_id = 1`, `token_hash = encode(digest('<raw>', 'sha256'), 'hex')`);
a notification number — in a PHP CLI script `require 'app/bootstrap.php'; require 'app/secrets.php';`, set `$_SESSION['member_id'] = 1; db_apply_context(db());`,
`$s = store_tenant_secret(db(), 'scratch-twilio', 'channel', 'twilio', 'x', 1);` then insert
`notification_endpoints (channel, address, secret_id, config) VALUES ('sms', '+15555550100', $s, '{"account_sid":"AC0"}')`;
a verified phone for member 1: `member_channel_identities (member_id, channel, address, verified_at) VALUES (1, 'sms', '+15555550101', now())`.
A super-admin holds every application, so member 1 can be texted. Nothing is ever sent: texts only wait in the table.

```bash
curl -s -i -X POST http://127.0.0.1:8089/api/v1/notify/sms.php -H 'Authorization: Bearer <raw>' -H 'Content-Type: application/json' \
  -d '{"member_id":1,"text":"Shift approved","idempotency_key":"shift-1"}'      # 202 the first time, 200 + replayed the second
```

## Done when

- The migration applies cleanly after db/197 on a fresh database, and a duplicate `(application_id, idempotency_key)` cannot be inserted.
- First request with a key → 202 and one row carrying the key; the same request again → 200, the same `id`, `replayed: true`, no new row,
  no new activity entry; the key with another member or text → 409 `idempotency_conflict`; an invalid key → 422 `invalid`.
- Requests without a key, the refusals, the limits and `GET ?id=` behave as before.

Finish with a three-line summary of what you changed.
