# Help Desk benchmark tasks — authoring report

Repository: `maludb-os-helpdesk` (pristine HEAD `4214cb2`, untouched). Eight tasks, `hd-01` … `hd-08`; each starts from pristine HEAD
(+ its `base.patch` for the three bug fixes) and is independent of the others.

Validation was run in the sandbox image `maluos-agent-sandbox:1` with `work/taskdev/hd-tools/validate.sh <id>`: a fresh clone, `git apply base.patch`
(if any), run `bash /hidden/run.sh` → (a); `git apply reference.patch`, run twice → (b), (c). Final run of all eight: 2026-11-22.

| id | kind | summary | files (ref.) | hidden checks | (a) start state | (b) + reference | (c) again | runtime (a+b+c) |
|---|---|---|---|---|---|---|---|---|
| hd-01 | bugfix | SLA due times off by the schedule's UTC offset — `hd_business_add_minutes()` returns the local wall clock without converting back (PL/pgSQL; fix = new migration 017) | 1 | 16 | FAIL (5 passed, 11 failed) | PASS 16/0 | PASS 16/0 | 14 s |
| hd-02 | bugfix | HTMX canned-response insert cuts the draft by bytes, not characters: text misplaced / broken UTF-8 with non-ASCII drafts | 1 | 17 | FAIL (11 passed, 6 failed) | PASS 17/0 | PASS 17/0 | 18 s |
| hd-03 | bugfix | Every report omits the last day of its period (the exclusive end is the start of the `to` day) | 1 | 19 | FAIL (5 passed, 14 failed) | PASS 19/0 | PASS 19/0 | 18 s |
| hd-04 | feature | Merge one tag into another: PL/pgSQL `hd_merge_tags()` (migration), `merge_tags()`, the `settings.manage` handler with logging, a notice | 4 | 37 | FAIL (7 passed, 30 failed) | PASS 37/0 | PASS 37/0 | 17 s |
| hd-05 | feature | `hd_business_minutes_between()` — the inverse business-hours clock (migration), a PHP query function reading moments in the schedule's zone, `?elapsed=1` on the hours screen | 3 | 42 | FAIL (5 passed, 37 failed) | PASS 42/0 | PASS 42/0 | 16 s |
| hd-06 | feature | Inbox "Peek": read-only HTMX partial endpoint with a ticket's last n messages (notes only with internals), JSON twin, row button + region | 3 | 40 | FAIL (9 passed, 31 failed) | PASS 40/0 | PASS 40/0 | 19 s |
| hd-07 | feature | Markdown renderer: `~~strikethrough~~`, task-list items, aligned pipe tables, no change to existing output; standalone unit test | 2 | 49 | FAIL (25 passed, 24 failed) | PASS 49/0 | PASS 49/0 | 9 s |
| hd-08 | large-feature | Ticket checklist slice: migration (table + security-barrier view), feature file, add/toggle handlers, HTMX card, screen JSON, internal-only history | 8 | 67 | FAIL (3 passed, 5 failed — see caveat 3) | PASS 67/0 | PASS 67/0 | 19 s |

Required mix: 3 bug fixes (hd-01 PL/pgSQL timezone, hd-02 HTMX partial / multibyte, hd-03 off-by-one-day period); 4 small-to-medium features, of
which hd-04 and hd-05 are a numbered additive migration with a PL/pgSQL function plus PHP, hd-06 is the HTMX view/partial, hd-07 is pure PHP;
1 larger feature (hd-08, 8 files, migration + PHP + HTMX partial).

## Deliverables

- `specs/hd-0N.md`, `tasks/hd-0N/{task.json,reference.patch}` (+ `base.patch` for hd-01..03), `hidden/hd-0N/run.sh` + helpers.
- Authoring tools and logs (not deliverables): `work/taskdev/hd-tools/` (`validate.sh`, `newtask.sh`, `harness/`, `logs/<id>.{a,b,c}.log`,
  `val-<id>/` = the last validated tree); the reference working trees are `work/taskdev/hd-0N/`.

## How the hidden tests work

- Each `hidden/<id>/` is self-contained. Seven of them carry a copy of a small harness (`setup.sh`, `lib.php`, `dev_router.php`, `fake_kernel.php`,
  `dev_directory.json`) derived from the repo's own proof harness at pristine HEAD, so they do **not** use anything under the candidate's `tests/`.
  `setup.sh` builds a scratch database (`hd_hidden_<pid>`) from the candidate's `db/0*.sql`, exports the environment, starts the app with
  `php -S` on :8291 (router from `/hidden`) and a fake kernel on :8292, and syncs the fixture directory. hd-07 needs no database.
- From the candidate tree they rely only on: `db/0*.sql` applying in order, `bin/directory_sync.php`, the app itself.
- Output: one `ok   …` / `FAIL …` line per check, last line `N passed, M failed`, exit 0 only when M = 0. A migration that does not apply, an app
  that does not start, or a check script that crashes is reported as a failure with a final count line (never a silent exit).
- Checks are behavioural (HTTP status/JSON/HTML ids named in the spec, database state, SQL function results); none inspects source code.

## Caveats

1. **Shared scratch directory.** Another authoring agent (the `core-*` tasks) uses `work/taskdev/` at the same time and its `validate.sh` /
   `newtask.sh` there replaced mine early on (same file names). I moved my tools to `work/taskdev/hd-tools/` and did not touch its files afterwards.
   I ran its `validate.sh` once by accident with `hd-02` (it cloned the core repo into `work/taskdev/hd-02-val`); I removed that directory and the
   stray `hd-02.a.out`. Nothing of the core agent's was modified as far as I can tell, but it is worth a glance.
2. **hd-01 fix location.** The spec asks for a new migration `db/017_*.sql` (the repo's additive-migration rule); the hidden test applies all
   `db/0*.sql`, so an in-place fix of `db/007` also passes. Deliberate: behaviour is tested, not the file chosen.
3. **hd-08 start state** fails by crashing early (the table does not exist), so only 8 of the 67 checks are reported in (a); the count line is still
   printed and the exit code is 1. Similarly on hd-04..06 a few gate checks (404 for an unknown record) pass trivially on the start state because the
   endpoint does not exist yet.
4. **Exact strings.** hd-05 (sentence wording), hd-06 and hd-08 (element ids, a few fixed phrases like `2 earlier messages`, `2 of 4 done`) and hd-07
   (exact HTML, compared after removing line breaks between tags) are checked literally. Every such string is given verbatim in the spec; a solution
   that is functionally right but words or orders attributes differently will fail those checks.
5. **hd-02 caret unit.** The spec defines the caret as Unicode code points (what pristine PHP does with `mb_*`). A browser's `selectionStart` counts
   UTF-16 units, so astral characters (emoji) are a latent pre-existing mismatch in the app; a candidate that "fixes" that too would fail the emoji check.
   The spec states the unit explicitly.
6. **hd-03 midnight.** One check ("no dates → last 30 days includes today") inserts a ticket "now" and re-reads the report; it could misfire only if
   UTC midnight passes within that fraction of a second. All other checks use fixed timestamps.
7. **hd-07 reference** includes the `tests/unit/markdown_test.php` the spec asks for; the hidden test does not look at it (by instruction).
8. **Not done by the hidden tests:** `bin/build_action_registry.php --check` and the action manifest. The new endpoints (hd-04, hd-06, hd-08) are not
   added to `docs/helpdesk-action-manifest.md` / `mcp/action_registry.json`; the specs tell the agent to leave those alone. In the real repo that would
   be a follow-up step.
9. **Self-check commands in the specs** (`tests/setup_dev.sh`, `PROOFS=… tests/phase3/sliceN/run.sh`) were run in the sandbox against the reference
   trees and pass (slice 5 `apply`, slice 10 `period numbers`, slice 2 `vocabulary`, slice 1 `sla`, slice 3 `visibility filing`). They are safe only
   inside the sandbox — on a host with the application installed `setup_dev.sh` re-passwords the cluster roles (the repo's CLAUDE.md warns about it);
   the specs say "safe in this sandbox". The repo's `viewers` proof of slice 3 fails when run alone even on pristine HEAD (it depends on earlier proofs),
   so no spec points at it.
10. Nothing under `repos/` was modified (`git status` clean); no container other than short-lived `maluos-agent-sandbox:1` runs was started; no GPU use.
