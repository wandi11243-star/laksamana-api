# Plan 017: Bound crew-surface reads (riwayat, meToday, faces, kalibrasi)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisAttendanceService.php tests/Feature/Hris`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P3 | **Effort**: M | **Risk**: LOW | **Depends on**: plans/015-read-batching.md (share the month-range technique; stack conceptually if landed)
- **Category**: perf | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

The most-hit crew screens read the most: `riwayat()` fires one `shiftRange` per day for a month, `meToday` runs `jadwalLayar` + 7-day `sisaKemarin` + `locations()` + face counts, and HR `listFaces`/`kalibrasi` scan 7 days / load 90 days of audit `data` into memory. Read-only cost, no decision change.

## Current state

- `HrisAttendanceService.php:1260-1265` (`riwayat` per-day `shiftFor`); `:1375-1443` (`meToday` bundle); `:656-679` (`listFaces` 7-day audit scan + all AKTIF faces); `:686-722` (kalibrasi 90-day `data` load + persentil in PHP).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern on the attendance suites (locate: `tests/Feature/Hris/B1*.php` punch/riwayat + face/kalibrasi files — list exact files in Step 1) | all pass |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `HrisAttendanceService.php` only — month-range `shiftRange` for `riwayat()`; cap `sisaKemarin`/locations work in `meToday` (same values, fewer queries); bound `listFaces` audit window + aggregate `kalibrasi` in DB (or cache daily — pick one, document why).

**Out of scope**: queue decisions, status semantics, other services, frontend.

## Git workflow

- Branch: `advisor/017-crew-reads`
- Commit style `perf(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Inventory the exact test files

List the attendance/face/kalibrasi test files and run them green BEFORE changing anything (baseline).

**Verify**: baseline `Tests:` lines recorded → proceed.

### Step 2: Bound each read

One sub-step per method (riwayat → meToday → listFaces → kalibrasi), verifying focused tests after each.

**Verify**: identical outputs (existing tests unmodified and green).

## Test plan

- Existing suites pin outputs; add one volume test only if cheap (seeded audit rows + runtime bound), else note the gap in the report.

## Done criteria

- [ ] Same payloads, bounded queries (report per-method before/after counts); suites green; `plans/README.md` updated

## STOP conditions

- Any status/queue/score value changes (revert that hunk; report).
- Drift from excerpts.

## Maintenance notes

- New audit scans must be bounded from birth with an explicit window; reviewers should ask for the query count on audit-adjacent reads.
