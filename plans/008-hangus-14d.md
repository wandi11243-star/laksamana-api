# Plan 008: Align `hangus_dekat` with the 14-day product standard

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisBalanceService.php tests/Feature/Hris/B2BalanceTest.php docs/api/hris.md`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: bug | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

The balance summary flags batches expiring up to a month out as "segera hangus" (`$ambang = tambahBulan($today, 1)` with a "placeholder; B4 reminds at 14 days" comment at `HrisBalanceService.php:328`) while the perhatian box (`HrisPerhatianService.php:227-230`) uses +14 days. Same PH balance, two urgency signals. Default: align to 14 days (display-only window, reversible); document if the wider window was deliberate.

## Current state

- `HrisBalanceService.php:328` 1-month ambang + placeholder comment; `HrisPerhatianService.php:227-230` 14-day rule; `docs/api/hris.md:375-391` FIFO/expiry section describes the summary.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2BalanceTest.php` | all pass incl. updated threshold test |
| Lint | `docker exec lm-php php -l <file>` + `vendor/bin/pint --test <files>` | clean |

## Scope

**In scope**: `HrisBalanceService.php` (ambang only), `B2BalanceTest.php` (threshold test update/new), `docs/api/hris.md` (window documented).

**Out of scope**: perhatian logic, FIFO math, frontend (already filters 14 days client-side).

## Git workflow

- Branch: `advisor/008-hangus-14d`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Check for deliberate intent

Grep `hangus_dekat`/`segera hangus` consumers (frontend types, office-vue, docs). If any consumer depends on the 1-month window semantically (not just display), STOP and report.

**Verify**: consumer list in report → proceed.

### Step 2: Align + document

Use +14 days; document the window in `docs/api/hris.md`.

**Verify**: focused `Tests:` line green (update the threshold test deliberately, note old vs new expectation).

## Test plan

- Threshold test asserting 15–30-day-out batches are NOT flagged while ≤14-day ones are.

## Done criteria

- [ ] Single 14-day standard across summary and perhatian; test pins it; docs updated; `plans/README.md` updated

## STOP conditions

- A consumer needs the 1-month window (report; convert to an explicit parameter instead).
- Drift from excerpts.

## Maintenance notes

- If product later wants a heads-up vs urgent split, add a second explicit window — never silently widen this one.
