# Plan 032: Ledger correctable (per-row expiry adjust + dry-run import)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisBalanceService.php app/Modules/Hris/Http/V1/HrisBalanceController.php tests/Feature/Hris/B2BalanceTest.php docs/api/hris.md`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: MED | **Depends on**: plans/005-ledger-hardening.md (adjust invariants land first; stack conceptually if landed)
- **Category**: direction | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

During Jan–Feb 2027 parallel-with-Talenta comparison HR *will* find ledger rows to fix; today the only recourse is a blunt delta-adjust or a forbidden direct DB write (§0). A wrong first-expiry poisons every later FIFO deduction, so per-row expiry correction + a `--coba`-style dry-run import turns a forensics incident into a routine operation. In-repo precedent: `POST /hris/calendar/import` upserts by date; `hris:impor-karyawan` / `hris:impor-hr-lama [--coba]` roll back after reporting.

## Current state

- `POST /hris/balances/adjust {user, jenis, delta, catatan}` only; ledger is per-row with `kedaluwarsa`; FIFO-first-expiry-first (`docs/api/hris.md:375-391`); overview-style read precedent exists (`ringkasan`-style aggregates).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern: `php artisan test tests/Feature/Hris/B2BalanceTest.php` | all pass incl. new invariant tests |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: (a) row-targeted adjust endpoint (`{mutasi_id or (user, jenis, earn_batch_id), kedaluwarsa_baru, catatan}` — naming follows existing conventions; validate against FIFO ordering: reject expiry moves that break first-expiry-first, with the invariant test proving it); (b) dry-run import endpoint reusing the calendar-import shape (preview + apply, `--coba` semantics: report then roll back); (c) invariant tests (balance == Σ rows; expiry ordering preserved; FIFO result unchanged for unaffected batches); docs for both endpoints.

**Out of scope**: generic CSV importer (one HR dry-run cycle validates the shape first — do not build bulk until then), frontend, other modules.

## Git workflow

- Branch: `advisor/032-ledger-correctable`
- Commit style `feat(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Row adjust with ordering guard

Implement + invariant: expiry edit that would break FIFO order is rejected with the existing Indonesian style (check neighboring messages first).

**Verify**: focused `Tests:` line green.

### Step 2: Dry-run import

Preview endpoint (validates + reports, writes nothing) then apply endpoint (or `?coba=1` flag — match the calendar-import precedent, do not invent a third pattern).

**Verify**: preview-then-apply test: preview changes nothing, apply changes exactly the previewed rows.

### Step 3: Docs

Both endpoints in `docs/api/hris.md` (+ openapi paths if the file records them — check first).

## Test plan

- Invariant tests (Σ rows, ordering, FIFO stability) + preview/apply tests. No new harness.

## Done criteria

- [ ] Wrong-expiry correctable per-row with guardrails; import dry-run proven; invariants pinned; docs updated; `plans/README.md` updated

## STOP conditions

- FIFO ordering cannot be preserved under expiry edits without re-deriving history (report; do not invent a re-derivation engine here).
- Calendar-import precedent does not transfer (report the mismatch; do not invent a third pattern).
- Drift from excerpts.

## Maintenance notes

- Ledger math is money-adjacent: every new adjust mode needs invariant tests; reviewers should check balance == Σ rows first.
