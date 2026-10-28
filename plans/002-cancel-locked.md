# Plan 002: Locked-period check on cancel-after-approval

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php tests/Feature/Hris/B2RequestTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: bug | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`approve()` calls `pastikanTerbuka` per day (`HrisRequestService.php:333-337`), but `cancelLocked` refunds via `kembalikan()` and deletes Jadwal cells with no locked-period check anywhere on the path (`:240-262`). HR cancelling an approved request in a locked payroll month writes refund ledger rows and deletes roster cells inside a closed period.

## Current state

- `cancelLocked(array $me, HrisPengajuan $row)` at `:240-262`: final-state guard, owner/HR guard, then refund + `writeCells($row, [], true, ...)` + delete lampiran + audit — no `pastikanTerbuka` call.
- Mirror target: the per-day `periode->pastikanTerbuka()` loop used in `approve()`.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2RequestTest.php` | all pass incl. 1 new |
| Lint | `docker exec lm-php php -l <file>` + `vendor/bin/pint --test <files>` | clean |

## Scope

**In scope**: `HrisRequestService.php` (`cancelLocked` only), `tests/Feature/Hris/B2RequestTest.php` (1 new test).

**Out of scope**: approve path, version logic (plan 001), frontend, migrations.

## Git workflow

- Branch: `advisor/002-cancel-locked-period`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Mirror the approve guard

In `cancelLocked`, when status is DISETUJUI, iterate `tgl_mulai..tgl_selesai` through `periode->pastikanTerbuka()` before refund/cell-delete, exactly as `approve()` does. Refusal must leave ledger and cells untouched (throw before any write).

**Verify**: `php -l` clean.

### Step 2: Test

Add: approve a request, lock the period (mirror how existing locked-period tests set it — grep `pastikanTerbuka|kunci` in `tests/Feature/Hris`), then HR cancel → refused with the locked-period error; ledger and cells unchanged. Also assert an unlocked cancel still refunds (existing test `B2RequestTest.php:201` covers it — keep green).

**Verify**: `Tests:` line green.

## Test plan

- New locked-cancel test + existing refund test as the regression pin.

## Done criteria

- [ ] Locked-period cancel refused before any write; unlocked cancel still refunds; `Tests:` green; `php -l` + Pint clean; `plans/README.md` updated

## STOP conditions

- No locked-period test helper exists and building the locked state needs seed surgery (report what is missing; do not invent production helpers).
- Drift from excerpts.

## Maintenance notes

- Any future write path touching roster cells or the ledger must pass `pastikanTerbuka`; reviewers should check both directions (create and undo).
