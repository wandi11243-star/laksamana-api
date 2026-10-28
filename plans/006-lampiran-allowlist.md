# Plan 006: Attachment allowlist + quota (lampiran proof uploads)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php app/Modules/Hris/Http/V1/HrisRequestController.php tests/Feature/Hris/B2RequestTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: security | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`storeLampiran` trusts the data-URL header for mime, defaults to `.bin`, stores any bytes up to 10 MB with no allowlist, while any authenticated crew user can file unlimited 31-day requests each carrying a blob; downloads re-serve the stored mime. Fix: allowlist pdf/jpeg/png with server-side magic-byte check, plus a per-user pending-attachment quota.

## Current state

- `HrisRequestService.php:562-587` (`storeLampiran`: header-trusted mime, `.bin` default, 10 MB cap, no allowlist); controller `:50-57` caps the string at 14 MB vs 10 MB bytes service-side.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2RequestTest.php` | all pass incl. 2 new |
| Lint | `docker exec lm-php php -l <files>` + `vendor/bin/pint --test <files>` | clean |

## Scope

**In scope**: `storeLampiran` (allowlist + magic-byte verification; keep 10 MB cap), a pending-attachment quota (count of non-final requests with blobs per user — pick the smallest check that blocks mass storage abuse and document the threshold), `B2RequestTest.php` (2 new tests: hostile mime rejected; quota enforced).

**Out of scope**: object-store move, controller string cap (unchanged), frontend, other upload paths.

## Git workflow

- Branch: `advisor/006-lampiran-allowlist`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Allowlist + magic bytes

Accept only pdf/jpeg/png verified by content sniffing (not the data-URL header); reject others with the existing Indonesian `validation_failed` style message for uploads (check neighboring messages for the exact wording convention first).

**Verify**: `php -l` clean.

### Step 2: Pending-attachment quota

Cap blobs on non-final requests per user (suggest 10; record the number and why in code comment + report).

**Verify**: focused suite green.

### Step 3: Tests

Hostile `text/html` (or exe bytes) with lying header → rejected; quota breach → rejected with server message; valid jpeg passes (reuse the test fixture style already in the file).

**Verify**: `Tests:` line green; Pint clean.

## Test plan

- New cases in `B2RequestTest.php`; fixtures inline as base64 like existing upload tests.

## Done criteria

- [ ] Non-proof bytes rejected by content, not header; quota enforced; valid uploads unaffected; `Tests:` green; `plans/README.md` updated

## STOP conditions

- Existing valid fixtures use types outside the allowlist (report the fixture inventory; do not silently widen the allowlist — ask via STOP).
- Drift from excerpts.

## Maintenance notes

- New upload paths must reuse this check; reviewers should reject header-trusted mime.
- If HR ever needs other proof types, extend the allowlist deliberately with magic-byte coverage, never by header alone.
