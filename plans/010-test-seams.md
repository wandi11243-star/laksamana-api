# Plan 010: Gate test-only seams behind `runningUnitTests()`

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisUbahShiftService.php tests/Feature/Hris/UbahShiftTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: bug | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`HrisUbahShiftService.php:28-35` (`public static $ujiGagalTulis/$ujiSesudahTulis/$ujiSebelumCAS`) flip approval behavior mid-transaction from production code. Under a long-lived worker the seam persists across requests; accidental or malicious flipping silently changes shift-approval outcomes.

## Current state

- Static public seams read in the approval path; tests set them (`UbahShiftTest.php:417,467`).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=... DB_PORT=3307 ... docker exec ... lm-php php artisan test tests/Feature/Hris/UbahShiftTest.php` (same env pattern as other plans) | all pass |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `HrisUbahShiftService.php` (gate each seam read on `app()->runningUnitTests()` — or `App::runningUnitTests()` per repo import style; check first), `UbahShiftTest.php` (unchanged behavior expected).

**Out of scope**: other seams/flows, Octane adoption, frontend.

## Git workflow

- Branch: `advisor/010-test-seams`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Gate the seams

No-op unless running unit/feature tests. Keep test behavior identical.

**Verify**: `UbahShiftTest.php` `Tests:` line green (proves the seams still fire under test).

### Step 2: Grep for siblings

`grep -rn "ujiGagal\|ujiSesudah\|ujiSebelum\|\$uji" app/Modules/Hris/Services/ | head -20` — if other flows have the same pattern, gate them identically in this plan and note each.

**Verify**: full gate (focused file + any newly touched file's tests).

## Test plan

- Existing seam tests are the pin (they must still trigger the seams).

## Done criteria

- [ ] Seams inert outside tests; seam tests still pass; `plans/README.md` updated

## STOP conditions

- `runningUnitTests()` is false under the Pest harness for these tests (verify first with the existing tests — if the gate breaks them, STOP and report instead of forcing).
- Drift from excerpts.

## Maintenance notes

- New test seams must be gated from birth; reviewers should reject ungated statics.
