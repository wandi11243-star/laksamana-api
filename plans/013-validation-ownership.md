# Plan 013: Single validation ownership per boundary (controllers shape, services rule)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php app/Modules/Hris/Http/V1/HrisRequestController.php app/Modules/Hris/Http/V1/HrisTimController.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P3 | **Effort**: M | **Risk**: LOW | **Depends on**: none
- **Category**: tech-debt | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

The same field is validated twice with different rules/messages: controller `date_format/max:500/max:16` runs before service `PunchRules::tglValid`/`hariInclusive`/`mb_substr` + Indonesian `HrisError` (and `decide` status at both layers). A 400-char note passes both, a bad date fails with framework-English 422 at one layer or Indonesian 422 at the other depending on which trips first — and every rule change needs two edits.

## Current state

- `HrisRequestController.php:50-57` vs `HrisRequestService.php:125-145`; `decide` status `:113-116` vs in-list check `:288-291`; same pattern in `HrisTimController.php:138-142,215-219`.
- Convention to adopt: controllers validate shape only (`string/date_format/max`), services own ALL semantic rules and are the sole emitters of `HrisError`.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused suites | same docker pattern: `php artisan test tests/Feature/Hris/B2RequestTest.php tests/Feature/Hris/UbahShiftTest.php tests/Feature/Hris/KoreksiAbsenTest.php` | all pass |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `HrisRequestController.php` (decide/store/destroy: shape-only), `HrisTimController.php` (same flows), corresponding service semantic checks (move, not weaken), `CONTRIBUTING.md` (one convention paragraph).

**Out of scope**: message wording changes (keep both layers' current messages where they surface; only the *owner* of each check moves), other controllers, frontend.

## Git workflow

- Branch: `advisor/013-validation-ownership`
- Commit style `refactor(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Establish message provenance

For each duplicated check, determine which layer's failure the client actually sees today (run the focused tests with bad input and read the code/message). Record the matrix; any check where the CONTROLLER's English message is the one clients depend on → STOP and report that check (contract risk), do not move it silently.

**Verify**: matrix in report → proceed on the safe subset.

### Step 2: Move semantics to services

Controllers keep shape-only rules; services own the rest. Error codes/messages reaching clients must be byte-identical to today for every existing test input.

**Verify**: focused suites green unmodified (proves no contract drift).

## Test plan

- No new tests (behavior-preserving; existing suites pin the contract). If a message changes unavoidably, that is a STOP, not a test update.

## Done criteria

- [ ] Each field validated once; client-visible codes/messages byte-identical; suites green; convention documented; `plans/README.md` updated

## STOP conditions

- Any client-visible message/code changes (report the exact case).
- The `lang/` unpublished state makes controller messages inconsistent (report; do not standardize silently).
- Drift from excerpts.

## Maintenance notes

- New endpoints follow shape-in-controller/semantics-in-service; reviewers should reject duplicated rules.
