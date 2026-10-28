# Plan 015: Batch the hot read paths (roster memo, names, FIFO aggregate)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisBalanceService.php app/Modules/Hris/Services/HrisLingkup.php app/Modules/Hris/Services/HrisRequestService.php app/Modules/Hris/Services/HrisScoreService.php app/Modules/Hris/Services/HrisDisiplinService.php app/Modules/Hris/Services/HrisMealService.php app/Modules/Hris/Services/HrisRekapAbsensiService.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: LOW | **Depends on**: none
- **Category**: perf | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Per-row queries on hot paths: `antreanKepala` full-scan + per-row `divisiUser`; `divisionMemberIds` re-scans the roster per call; `batchFIFO` issues one SUM per earn batch inside the ledger lock; score/discipline/meal/rekap shapes call `userById` per row while sibling services already pre-warm names. Same arithmetic, far fewer round trips.

## Current state

- `HrisRequestService.php:512-532` (`antreanKepala` per-row `requesterDivisi` + `shape`); `HrisLingkup.php:187-208` (roster re-scan per call); `HrisBalanceService.php:84-102` (`batchFIFO` + per-batch `sisaBatch` SUM); `HrisScoreService.php:189-196`, `HrisDisiplinService.php:97-104`, `HrisRekapAbsensiService.php:77-81`, `HrisMealService.php:290-310` (per-row `userById`/`gradeOf`); precedent: `hangatkanNama` (`HrisRequestService.php:69-92`) + `namesByIds`.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Module suites | same docker pattern per touched area: `php artisan test tests/Feature/Hris/B2BalanceTest.php tests/Feature/Hris/B2RequestTest.php tests/Feature/Hris/B3ScoreTest.php tests/Feature/Hris/B3MealTest.php tests/Feature/Hris/RekapAbsensiTest.php` (+ discipline suite file — locate first) | all pass |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope** (behavior-preserving, same values out):
- Request-scoped memo for `rosterWithDivisi()`/`divisiUser()` (per-request cache in `JadwalService`/container; pass the map into loops).
- `namesByIds` pre-warm in the 4 lagging shapes (score, disiplin, rekap, meal `gradeOf`/`namaOf`).
- One `GROUP BY batch_id` remainder aggregate replacing the per-batch `sisaBatch` loop in `batchFIFO` (keep FIFO order by kedaluwarsa); reuse it in `gunakan`/`kembalikan`/`hanguskan` where the loop repeats.

**Out of scope**: semantics, ordering, thresholds (FIFO order, expiry, hangus keys unchanged), other services.

## Git workflow

- Branch: `advisor/015-read-batching`
- One commit per bullet above (3 commits). Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Roster memo + names pre-warm

Cache per request; thread maps into loops. Verify per-service suites green after each file.

### Step 2: FIFO aggregate

Single grouped SUM; identical remainder sets (prove with existing FIFO/hangus tests unmodified).

### Step 3: Full gate for all touched suites

**Verify**: all listed suites green; Pint clean.

## Test plan

- No new tests required (existing FIFO/hangus/list tests pin values). Add one only if a loop's edge (empty roster, zero batches) lacks coverage and is touched.

## Done criteria

- [ ] Same payloads, fewer queries (note per-area query-count deltas in report, measured via query log or test timing — do not invent numbers); suites green; `plans/README.md` updated

## STOP conditions

- Any value/order/threshold changes (revert that hunk; report).
- `Sesi::roster()` is already cached underneath (verify first — if so, drop that sub-bullet and note why).
- Drift from excerpts.

## Maintenance notes

- New per-row lookups must pre-warm; reviewers should reject `userById`-in-loop and uncached roster scans.
