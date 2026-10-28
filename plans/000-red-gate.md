# Plan 000: Red gate — move `hrisHoliday()` into the shared helpers

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- tests/Feature/Hris/helpers.php tests/Feature/Hris/B2CalendarTest.php tests/Feature/Hris/B2BalanceTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: S | **Risk**: LOW | **Depends on**: none (gate for every other plan)
- **Category**: tests | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`hrisHoliday()` is defined in `B2CalendarTest.php:19`, not in `helpers.php` — so any single-file run of `B2BalanceTest.php` fatals with `Call to undefined function hrisHoliday()` (2 failed / 5 passed on main). Every plan in this batch verifies per-file; the gate must be green first.

## Current state

- `tests/Feature/Hris/B2CalendarTest.php:19`: `function hrisHoliday(string $tgl, string $nama = 'Libur uji'): void` (plain function in a test file).
- Every Hris test file starts with `require_once __DIR__.'/helpers.php'`; `helpers.php` holds the other `hris*` helpers and is the file single-file runs always load.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Single file | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2BalanceTest.php` | 7 passed, 0 failed |
| Folder (module gate) | same env with `tests/Feature/Hris/B2CalendarTest.php` | all pass |
| Lint | `docker exec lm-php php -l <files>` | clean (Pint n/a for test files? run `vendor/bin/pint --test` on them too) |

## Scope

**In scope**: move the function verbatim into `tests/Feature/Hris/helpers.php` (keep signature, default, body byte-identical), delete it from `B2CalendarTest.php`.

**Out of scope**: any behavior change, other helpers, production code.

## Git workflow

- Branch: `advisor/000-red-gate`
- Commit style `test(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Move verbatim

Copy the exact function into `helpers.php` (next to the other `hris*` date/helpers), delete from `B2CalendarTest.php`. Byte-identical body.

**Verify**: `php -l` on both files.

### Step 2: Prove the gate

Single-file run green (7/7), calendar file green, then the Hris folder run below once (it takes minutes on first migrate — run in background if needed, but this plan must see its `Tests:` line):
`php artisan test tests/Feature/Hris` with the same env.

**Verify**: `Tests:` line fully green; Pint clean.

## Test plan

- The moved helper + existing tests are the pin (no new tests).

## Done criteria

- [ ] Single-file `B2BalanceTest.php` green standalone; folder run green; `plans/README.md` updated

## STOP conditions

- The function relies on file-local state in `B2CalendarTest.php` (report; do not move blindly).
- Drift from excerpts.

## Maintenance notes

- New shared test helpers go in `helpers.php` from birth; reviewers should reject helper functions defined inside single test files.
- All later plans stack on (or rebase onto) this commit so their per-file verification works.
