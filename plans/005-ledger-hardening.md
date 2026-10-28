# Plan 005: Ledger service hardening (adjust cap + failure reporting)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisBalanceService.php app/Modules/Hris/Services/HrisRequestService.php tests/Feature/Hris/B2BalanceTest.php tests/Feature/Hris/B2RequestTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: bug | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Two defense-in-depth gaps: (1) the ±365 adjust cap lives only in the controller — any present/future in-app caller bypasses it, allowing an unbounded single ledger move; (2) approval write failures convert everything (including programming errors) into `jadwal_tulis_ditolak` 422 with no `report()` and no audit row, so real bugs surface as "ask the Jadwal admin" and leave no trail.

## Current state

- `HrisBalanceController.php:97` caps `delta` at ±365; `HrisBalanceService.php:206-228` (`adjust`) checks only `delta !== 0` and non-empty reason.
- `HrisRequestService.php:355-363` (`catch (\Throwable)` → `jadwal_tulis_ditolak` 422, no report, no audit); contrast `HrisUbahShiftService.php:539-546` (`terapkan` does `report($e)` + audit `ubah_shift_gagal_terap`).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2BalanceTest.php tests/Feature/Hris/B2RequestTest.php` | all pass incl. 2 new |
| Lint | `docker exec lm-php php -l <files>` + `vendor/bin/pint --test <files>` | clean |

## Scope

**In scope**: `HrisBalanceService::adjust()` (enforce `abs($delta) <= 365`), `HrisRequestService` approve path (report + audit `pengajuan_gagal_tulis` for non-`HrisError` Throwables before converting; keep converting expected `tidak_berhak`/`HrisError` cases), both test files (2 new tests).

**Out of scope**: controller rules (unchanged), frontend, other flows' seams.

## Git workflow

- Branch: `advisor/005-ledger-hardening`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Service cap

Enforce the cap in `adjust()` so the invariant lives with the ledger.

**Verify**: `php -l` clean.

### Step 2: Report + audit unexpected failures

`report($e)` and audit non-`HrisError` Throwables; preserve the existing user-facing 422 conversion.

**Verify**: focused suites green.

### Step 3: Tests

Service-level over-cap adjust → 422 without touching the controller; stubbed `saveCells` throw → audit row exists + `jadwal_tulis_ditolak` still returned (mirror how ubah-shift failure tests stub the writer — read that test first).

**Verify**: `Tests:` lines green; Pint clean.

## Test plan

- New unit-ish service tests through the existing module test files; no new harness.

## Done criteria

- [ ] Cap enforced at service layer; unexpected failures reported + audited; tests pin both; module suites green; `plans/README.md` updated

## STOP conditions

- The ubah-shift stub pattern does not transfer (report; design the stub from the writer interface instead of improvising).
- Drift from excerpts.

## Maintenance notes

- New ledger entry points must go through `adjust()` (never direct inserts); reviewers should check both `report()` and audit on every new catch-all.
