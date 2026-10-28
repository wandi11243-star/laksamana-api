# Plan 016: Prefetch the rekap month (kill the per-cell shift query)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRekapAbsensiService.php app/Modules/Hris/Services/HrisAttendanceService.php tests/Feature/Hris/RekapAbsensiTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: MED | **Depends on**: plans/015-read-batching.md (same area; stack conceptually — rebase onto it if landed)
- **Category**: perf | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Rekap for N crew × 30 days issues a `shiftRange` query per cell plus per-crew account lookups and per-MASUK `shape()` calls — linear degradation on the most data-heavy HR screen, never tested at volume.

## Current state

- `HrisRekapAbsensiService.php:66-89` (karyawan × day → `shiftFor` → one-day `shiftRange` + `defaultShift` chain); `:77-83` (`userById` per crew); `:132-135` (`shape()` per MASUK for lateness).
- Status logic (HADIR/TELAT/ALFA/LIBUR/...) must not change — the day-cell decision table is the contract.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern: `php artisan test tests/Feature/Hris/RekapAbsensiTest.php` | all pass incl. new golden test |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `HrisRekapAbsensiService.php` (month-range `shiftRange` prefetch → in-memory `u|d` map; `namesByIds` for crews; keep per-day status logic identical), `RekapAbsensiTest.php` (golden-output test for one fixed month fixture).

**Out of scope**: status semantics, other services, frontend.

## Git workflow

- Branch: `advisor/016-rekap-prefetch`
- Commit style `perf(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Golden test first

Write a golden-output test for one fixed month (all status kinds incl. overnight, libur, cuti, ALFA) against CURRENT code; it must pass unmodified (it pins, not drives).

**Verify**: new test green on unmodified code → proceed.

### Step 2: Prefetch

Replace per-cell queries with the month map; names via pre-warm.

**Verify**: golden + full file green; `tsc`-n/a; Pint clean.

## Test plan

- Golden test is the deliverable's pin; run the module file only.

## Done criteria

- [ ] Golden output byte-identical before/after; per-cell `shiftRange` gone (grep); `Tests:` green; `plans/README.md` updated

## STOP conditions

- Any status flips on the golden fixture (revert; report the cell).
- Per-crew data differs by divisi in a way the map key `u|d` misses (report; do not widen the key silently).
- Drift from excerpts.

## Maintenance notes

- Future rekap logic changes must extend the golden fixture first; reviewers should demand query-count awareness on this path.
