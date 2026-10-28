# Plan 021: Audit/score volume tests (seeded bulk + query bounds)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisAttendanceService.php app/Modules/Hris/Services/HrisScoreService.php tests/Feature/Hris`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P3 | **Effort**: M | **Risk**: LOW | **Depends on**: none
- **Category**: tests | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

The heaviest HR aggregates have no volume pins: `listFaces` scans 7 days of audit + all AKTIF faces, `kalibrasi` loads 90 days of `data` into memory for percentiles, `hitung` runs 6 component queries each, `nominalUntuk` up to 4 fallback queries. Face tests use synthetic Hadamard descriptors, never skewed real-model score distributions — so calibration percentiles are untested where they matter.

## Current state

- `HrisAttendanceService.php:656-679` (listFaces), `:686-734` (kalibrasi + cekLog), `HrisScoreService.php:120-155` (`hitung` via Komponen*), `HrisMealService.php:102-113` (`nominalUntuk` fallbacks); face fixtures synthetic (`tests/Feature/Hris/helpers.php:53-77`).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern on the new/existing face/score/meal test files | all pass incl. new volume tests |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: test files only — (a) seed N audit `wajah_dicek` + M wajah rows, assert `listFaces`/`kalibrasi` correct with a query-count or time bound (use the harness's query log, not wall-clock flakes — bound queries, not seconds); (b) skewed-score calibration test; (c) multi-component `hitung` test with all 6 components active.

**Out of scope**: production changes, fixture-model changes, other files.

## Git workflow

- Branch: `advisor/021-volume-tests`
- Commit style `test(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Fixture recon

Confirm seedable audit/face/score builders and the query-log access pattern used elsewhere in the suite (grep `DB::getQueryLog|Event::listen` in tests/).

**Verify**: list → proceed; unseedable axis = STOP for that axis only.

### Step 2: Write volume pins

Bounded-query assertions (not wall-clock); skewed calibration; full `hitung`.

**Verify**: focused `Tests:` lines green; run each new test 3× (flaky = STOP and report, do not retry-loop).

## Test plan

- New volume tests as above; no harness changes.

## Done criteria

- [ ] Volume pins green and deterministic; no production files touched; `plans/README.md` updated

## STOP conditions

- Bounds can only be asserted by wall-clock (report; skip that assertion, keep correctness parts).
- A pin fails on current behavior (file it; do not fix).
- Drift from excerpts.

## Maintenance notes

- If plan 017 bounds these reads, these pins prove the bounds hold; whoever reverts to scans will break them loudly.
