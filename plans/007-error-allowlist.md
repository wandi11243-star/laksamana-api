# Plan 007: Allowlist RuntimeException messages at the API boundary

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Http/V1/HrisBaseController.php tests/Unit`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: security | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`HrisBaseController::failure()` (`:49-51`) returns any non-PDO `RuntimeException` message as client-facing `rejected` 422. Producers include user-enumerating strings (`JadwalService.php:817` `'Pengguna tidak dikenal: '.$uid`) and reworded internals (`HrisRequestService.php:359-362`). Internal identifiers become an enumeration/probing channel for any authenticated caller.

## Current state

- `failure()` maps other Throwables to logged `server_error` but passes RuntimeExceptions through. Message text is the only thing changing; codes stay.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Unit tests | `docker exec lm-php php artisan test --testsuite=Unit` | all pass incl. new |
| Lint | `docker exec lm-php php -l <file>` + `vendor/bin/pint --test <files>` | clean |

## Scope

**In scope**: `HrisBaseController.php` (`failure()` only), new `tests/Unit/HrisFailureTest.php` (or extend the existing controller-failure test file if one exists — check first).

**Out of scope**: producer messages (unchanged), other controllers, frontend.

## Git workflow

- Branch: `advisor/007-error-allowlist`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Inventory RuntimeException producers

Grep `throw new \RuntimeException` under `app/Modules/Hris` + `app/Modules/Jadwal` (the known caller). Classify each as safe-to-show (user-actionable, no identifiers/internals) or not.

**Verify**: list in your report → proceed.

### Step 2: Allowlist + generic fallback

`report()` every RuntimeException; return the message only for the explicit allowlist, otherwise a generic Indonesian `rejected` message (reuse the existing generic wording if one exists — check `ApiResponse`/lang first).

**Verify**: Unit tests green.

### Step 3: Tests

Safe message passes through byte-identical; enumerating message becomes generic (assert the `uid` does NOT appear in the response).

**Verify**: Unit suite green; Pint clean.

## Test plan

- New Unit tests (DB-free, fast); no Feature tests needed.

## Done criteria

- [ ] No internal identifiers leak via RuntimeException; allowlisted messages unchanged; Unit green; `plans/README.md` updated

## STOP conditions

- A producer message is load-bearing for frontend logic keyed on message text (grep the frontend repo for the string first; if found, report instead of changing it).
- Drift from excerpts.

## Maintenance notes

- New `throw new \RuntimeException` with user-facing text must be added to the allowlist explicitly; reviewers should reject pass-through by default.
