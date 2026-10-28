# Plan 003: Anchor LIKE-prefix idempotency checks on the `#` chunk separator

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisBalanceService.php app/Modules/Hris/Services/HrisRequestService.php tests/Feature/Hris/B2BalanceTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: bug | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Three idempotency checks match `sumber_id LIKE 'prefix%'` against a `UNIQUE(sumber_tipe, sumber_id)` column: a legacy id `12` matches an existing `123…` row (skipped CUTI deduction → balance too high), or a false idempotent-hit returns another source's usage rows (wrong refund / double-spend accounting).

## Current state

- `HrisBalanceService.php:169-170` (`gunakan`) and `:241-252` (`kembalikan`): `where('sumber_id', 'like', $prefix.'%')`.
- `HrisRequestService.php:623-624` (`syncCutiJadwalLama`): `where('sumber_id', 'like', $jid.'%')`.
- Chunk ids reportedly use a `#` separator (`#n`, `#k…`) — verify first.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2BalanceTest.php` | all pass incl. new collision test |
| Lint | `docker exec lm-php php -l <file>` + `vendor/bin/pint --test <files>` | clean |

## Scope

**In scope**: the three `where(... 'like', ...)` call sites above, `tests/Feature/Hris/B2BalanceTest.php` (collision regression test).

**Out of scope**: chunk-id format changes, FIFO logic, frontend, migrations.

## Git workflow

- Branch: `advisor/003-like-anchor`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Confirm the chunk format

Grep how chunk suffixes are built (`'#'` in `HrisBalanceService.php` earn/gunakan/kembalikan). If chunks are NOT `#`-separated, STOP and report the actual separator/format.

**Verify**: quote the builder lines in your report → proceed.

### Step 2: Anchor the matches

Change to match `= prefix OR LIKE prefix.'#%'` at all three sites, so only true chunk suffixes match.

**Verify**: `php -l` clean.

### Step 3: Collision test

Add: seed a row with `sumber_id = 'X123'` then run the guarded path with prefix `'X12'` → must NOT hit (deduction proceeds / refund uses correct rows).

**Verify**: `Tests:` line green.

## Test plan

- New prefix-collision test; existing FIFO/idempotency tests pin the preserved behavior.

## Done criteria

- [ ] No bare `prefix%` LIKE remains on these paths; collision test passes; full module file green; `php -l` + Pint clean; `plans/README.md` updated

## STOP conditions

- Chunk format is not `#`-separated (report actual format; do not redesign ids here).
- Drift from excerpts.

## Maintenance notes

- All future idempotency keys with chunked suffixes must use the anchored form; reviewers should reject new `prefix%` LIKEs on unique columns.
