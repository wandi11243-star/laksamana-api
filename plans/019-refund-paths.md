# Plan 019: Refund/cancel danger-path tests

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisBalanceService.php app/Modules/Hris/Services/HrisHarianService.php tests/Feature/Hris/B2BalanceTest.php tests/Feature/Hris/B2RequestTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: M | **Risk**: LOW | **Depends on**: plans/002-cancel-locked.md (cancel semantics), plans/003-like-anchor.md (refund idempotency)
- **Category**: tests | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Cancel-after-approve is the money-adjacent path (refund ledger + roster cell delete + event), yet only the happy path is tested (`B2RequestTest.php:201`). Expired-batch refunds, double-cancel replay, writer-failure rollback, transition sync, and roster reconciliation have zero coverage — exactly where silent data loss or double-spend would hide.

## Current state

- Untested: batch-asal-hangus refill (`HrisBalanceService.php:261-264`, +3 bln new batch), second `kembalikan` replay (`:251-255`), `jadwal_tulis_ditolak` + auto-refund (`HrisRequestService.php:353-363`), `syncCutiJadwalLama` skip paths (`:605-648`), `rekonsiliasiJadwal` (`HrisHarianService.php:124-156`) — no test references `syncCuti*`/`rekonsiliasi*`.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern: `php artisan test tests/Feature/Hris/B2BalanceTest.php tests/Feature/Hris/B2RequestTest.php` (+ the harian/rekap file you add the recon test to) | all pass incl. 5 new |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: test files only — 5 new tests: (a) cancel where source batch expired → new +3-month batch; (b) double cancel → single refund set; (c) stubbed `saveCells` throw → balance intact + `jadwal_tulis_ditolak`; (d) `syncCutiJadwalLama` skip-saldo-kurang path; (e) `rekonsiliasiJadwal` finds a missing cell. Read each target's fixture needs first (mirror existing fixtures in the same files).

**Out of scope**: production behavior (a failing pin = STOP with evidence, do not fix here), other files.

## Git workflow

- Branch: `advisor/019-refund-paths`
- Commit style `test(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Fixture recon

Confirm each path's fixture shape (expired PH batch; stub point for `saveCells` — mirror the ubah-shift writer-stub pattern; `syncCuti` seed rows; roster hole).

**Verify**: list in report → proceed; un-buildable fixture = STOP for that case only, continue the rest.

### Step 2: Write the 5 pins

Each must PASS against unchanged behavior (they pin, not drive).

**Verify**: full focused `Tests:` lines green.

## Test plan

- 5 pins as above; no harness changes.

## Done criteria

- [ ] 5 danger paths pinned green; no production files touched (`git status` shows tests only); `plans/README.md` updated

## STOP conditions

- A pin fails on current behavior (real bug — file with evidence; do not fix).
- A fixture cannot be built with available seeds (report which; continue the rest).
- Drift from excerpts.

## Maintenance notes

- These pins turn future behavior changes into loud failures; whoever changes cancel/refund/recon must update them deliberately.
