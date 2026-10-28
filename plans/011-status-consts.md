# Plan 011: Model status constants for `HrisPengajuan`

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris app/Modules/Hris/Services/HrisRequestService.php tests/Feature/Hris/B2RequestTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P3 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: tech-debt | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`HrisRequestService.php` matches 12 raw literals across a two-step state machine (`MENUNGGU` vs `MENUNGGU_HRD` mixup compiles fine); sibling models (`HrisKoreksiAbsen:17-23`, `HrisUbahShift:17-25`, `HrisPerubahanProfil:17-25`) all define `public const` per status while `HrisPengajuan.php:1-35` (docblock only) defines none. Typo-prone and ungreppable.

## Current state

- 12 literals in the one service; sibling const precedent confirmed; model has docblock only.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `... docker exec ... lm-php php artisan test tests/Feature/Hris/B2RequestTest.php tests/Feature/Hris/B1DecisionTest.php` | all pass |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `app/Modules/Hris/Models/HrisPengajuan.php` (add 5 consts), `HrisRequestService.php` (mechanical replace), `B2RequestTest.php` (no changes expected; green pin).

**Out of scope**: other services/models, behavior changes, frontend (values byte-identical).

## Git workflow

- Branch: `advisor/011-status-consts`
- Commit style `refactor(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Add consts + replace

Add `MENUNGGU/MENUNGGU_HRD/DISETUJUI/DITOLAK/DIBATALKAN` consts; replace literals in the one service (values byte-identical — verify with `grep -rn "'MENUNGGU" app/Modules/Hris/Services/HrisRequestService.php` returning empty after).

**Verify**: focused suites green.

## Test plan

- No new tests (pure rename pinned by existing suites).

## Done criteria

- [ ] Zero raw status literals in the service; values unchanged; suites green; `plans/README.md` updated

## STOP conditions

- A literal is built dynamically (concatenation/interpolation) — report it; do not const-ify dynamic strings.
- Drift from excerpts.

## Maintenance notes

- New request states must extend the consts; reviewers should reject new raw literals.
