# Plan 001: Version guard on request decide + cancel (409 version_conflict)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php app/Modules/Hris/Http/V1/HrisRequestController.php tests/Feature/Hris/B2RequestTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: bug | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Two deciders (head + HRD, or a stale tab) silently overwrite each other on leave requests — the one flow with a two-step approval chain is the one without the guard. `shape()` already exposes `'berubah' => (int) $r->version` (`HrisRequestService.php:207`) that nothing consumes, and the sibling flows (ubah-shift, koreksi) already enforce it. The frontend (`laksamana-hris`) already sends `?berubah=` and handles `version_conflict`/`already_decided`.

## Current state

- `decide()` re-reads with `lockForUpdate()` but never version-checks (`HrisRequestService.php:271-277`); `decideLocked` checks only status/nota (`:285-328`); `cancel`/`cancelLocked` same (`:233-262`).
- Controller validates only `{status, nota}` and takes no body on destroy (`HrisRequestController.php:98-126`).
- `HrisDivisiService::assertVersion()` exists (`:245-253`) but throws code **`conflict`** — verify what code the sibling flows actually surface and what the frontend catches before choosing the request-path code.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2RequestTest.php` | all pass incl. 2 new |
| Lint | `docker exec lm-php php -l <file>` per touched file | no syntax errors |
| Pint (modified files) | `docker exec lm-php vendor/bin/pint --test <files>` | clean |
| Typecheck-ish | `docker exec lm-php php artisan route:list --path=api/v1/hris 2>&1 \| head -3` | exit 0 |

(Executor runs inside the `lm-php` container context or an equivalent worktree with the same env; never run the full suite, never twice, per repo pass criteria.)

## Suggested executor toolkit

- Existing conflict test: `B1DecisionTest.php:65` (punch `version_conflict`); mirror its two-decider shape.

## Scope

**In scope**: `HrisRequestService.php` (`decide`/`decideLocked`/`cancel`/`cancelLocked` + version compare), `HrisRequestController.php` (`decide`: nullable `berubah`; `destroy`: accept `?berubah=`), `tests/Feature/Hris/B2RequestTest.php` (2 new tests), `docs/api/hris.md` (document `berubah` + 409 code for these endpoints).

**Out of scope**: ubah-shift/koreksi/profil flows; `shape()` changes (plan 004); locked-period logic (plan 002); any migration.

## Git workflow

- Branch: `advisor/001-request-version`
- Commit style like repo (`fix(hris): ...`; see `git log --oneline -5`); message must cite the `Tests:` line.
- Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Align the 409 code

Grep the actual 409 codes surfaced by sibling decide paths and what the frontend catches (`version_conflict` vs `conflict`). Decision: request paths emit **`version_conflict`** (frontend-compatible); implement the compare so it throws exactly that (do not change sibling flows).

**Verify**: note the grep hits in your report → proceed.

### Step 2: Thread `berubah`

Accept nullable `berubah` in `decide`/`destroy` validation; compare against the locked re-read (`assertVersion`-equivalent inline or a call, but emitting `version_conflict`); absent token = old behavior (additive, legacy-safe).

**Verify**: `php -l` on both files.

### Step 3: Rejection note on DITOLAK

Sibling flows throw `validation_failed / 'Penolakan wajib disertai catatan untuk kru.'` on empty catatan; copy that guard verbatim into `decideLocked` before the MENUNGGU branch and require-when-DITOLAK in the controller. (Frontend already sends nota; this only hardens the contract.)

**Verify**: focused suite green.

### Step 4: Tests

Add: (a) two deciders sequential on `MENUNGGU_HRD` with stale `berubah` → 409 `version_conflict`, first decision stands; (b) cancel with stale `berubah` after decide → 409; (c) DITOLAK without nota → 422 `validation_failed`.

**Verify**: `php artisan test tests/Feature/Hris/B2RequestTest.php` → `Tests:` line all passing.

### Step 5: Docs

Document nullable `berubah` + 409 + rejection-note rule in `docs/api/hris.md` request endpoints.

**Verify**: Pint clean on touched files.

## Test plan

- New tests in `B2RequestTest.php` as above; pattern: `B1DecisionTest.php:65`.
- Full gate is the module file only (never the whole suite).

## Done criteria

- [ ] Stale decide/cancel → 409 `version_conflict`; absent token behaves as before
- [ ] DITOLAK without nota → 422; `B2RequestTest.php` `Tests:` line green
- [ ] `php -l` + Pint clean; docs updated; `plans/README.md` row updated

## STOP conditions

- Sibling flows emit a different code than assumed and unifying breaks their tests (report the matrix; do not change siblings).
- A migration turns out necessary (report; this plan is code-only).
- Drift from excerpts.

## Maintenance notes

- Every future decide/cancel endpoint must accept and compare `berubah`; reviewers should reject version-less writes.
- If the backend later requires the token, the frontend already sends it.
