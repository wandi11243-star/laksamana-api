# Plan 018: Ledger concurrency characterization tests

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisBalanceService.php tests/Feature/Hris/B2BalanceTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: M | **Risk**: LOW | **Depends on**: plans/003-like-anchor.md (idempotency semantics pinned; stack conceptually if landed)
- **Category**: tests | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

The most dangerous paths — two approvals spending the same days, cancel-vs-approve races, refund replay, earn replay — have only sequential tests. A lock/idempotency regression ships silently. Ubah-shift already has race seams + tests (`HrisUbahShiftService.php:28-35`, `UbahShiftTest.php:417,467`); the ledger needs its net.

## Current state

- `gunakan()` (`:165-201`: lock + idempotent hit + FIFO in transaction), `kembalikan()` (`:249-279`: lock + `PENGEMBALIAN` check), `earn()` (`:108-147`); sequential coverage only (`B2BalanceTest.php:73-120`).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern: `php artisan test tests/Feature/Hris/B2BalanceTest.php` | all pass incl. 3 new |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `tests/Feature/Hris/B2BalanceTest.php` only (3 new tests). No production changes in this plan.

**Out of scope**: lock/idempotency implementation changes (if a test exposes a real race, STOP and file it — do not fix here), other files.

## Git workflow

- Branch: `advisor/018-ledger-races`
- Commit style `test(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Two-connection interleaving

Open a second PDO connection to the same test DB (see how `atomic()`/transactions wrap tests — a second `DB::connection('core')` handle participates independently). Interleave: conn A starts `gunakan` (holds lock), conn B attempts same spend → B must get `saldo_kurang` or serialize after A (assert exactly one outcome class, document which the implementation guarantees).

**Verify**: deterministic pass ×3 runs (flaky here = STOP and report, do not retry-loop).

### Step 2: Replay pins

`kembalikan()` twice with same key → identical row set, no duplicate `PENGEMBALIAN`; `earn()` same key twice → single earn.

**Verify**: `Tests:` line green.

## Test plan

- 3 tests as above; if the harness cannot hold two competing transactions (test-transaction wrapping interferes), use two *processes* (parallel `artisan test --filter`) with a shared fixture row and assert the invariant (single winner) instead.

## Done criteria

- [ ] Races pinned (single-winner + replay-idempotent); deterministic (3 consecutive green runs); `plans/README.md` updated

## STOP conditions

- Harness cannot express the interleaving (report the blocker precisely; do not fake it with mocks).
- A test exposes a real race (file it with evidence; do not fix here).
- Drift from excerpts.

## Maintenance notes

- These tests guard the ledger's scariest invariant; any lock/idempotency change must keep them green.
- Full-suite runs are unaffected (new tests live in the module file only).
