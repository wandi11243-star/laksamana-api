# Plan 030: Idempotency keys for CUTI/PH/IZIN requests

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php app/Modules/Hris/Http/V1/HrisRequestController.php database/migrations tests/Feature/Hris/B2RequestTest.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: MED | **Depends on**: none (behaviorally independent; Team B review required before merge — see Steps)
- **Category**: bug | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Retried `POST /hris/requests` after a dropped response creates a genuine duplicate row: no key, and `create()` has no overlap/active-request guard (unlike koreksi/ubah-shift one-active gates), while balance is deducted at APPROVAL not filing — so duplicates are silent until HRD sees two rows. The sibling pattern (same key+payload → old row `200` + `dibuat:false`; different → 409) is proven in `HrisUbahShiftService`/`HrisKoreksiAbsenService`/`HrisProfilService`.

## Current state

- `store()` validates only `jenis/dari/sampai/alasan/lampiran*`; `create()` never reads a key; `hris_pengajuan` has no `idempotency_key` column (migration `2026_10_15_100000_create_hris_b2_tables.php:70-94`).
- OpenAPI documents replay+409 for the three keyed POSTs but only 201/401/403/422 for `postApiV1HrisRequests`.
- CLAUDE.md: greenfield-module migrations need Team B review — request it before merging (note the request in your report; do not merge yourself in any case).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern: `php artisan test tests/Feature/Hris/B2RequestTest.php` | all pass incl. 3 new |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: nullable `idempotency_key` column + unique `(user_id, idempotency_key)` migration (core connection; Team B review requested); `store()` accepts optional key (max 64); `create()` replays same key+payload (old row, `dibuat:false`-equivalent shape — mirror the sibling response shape, do not invent) and 409s on same key+different payload; `docs/api/hris.md` + `openapi.json` request schema.

**Out of scope**: frontend changes (sibling repo sends the key after backend availability), bulk idempotency, other endpoints.

## Git workflow

- Branch: `advisor/030-request-idempotency`
- Commit style `feat(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Migration (Team B review gate)

Write the additive nullable-column migration; run `php artisan migrate` on the test DB only to prove it applies + rolls back (`migrate:rollback --step=1`).

**Verify**: migrate + rollback clean → request Team B review (record request, proceed with code meanwhile).

### Step 2: Replay semantics

Mirror the sibling `ajukan()` replay exactly (same key+payload → old row; different → 409 `idempotency_bentrok` reusing `HrisError` + existing message from `errors.ts:21`'s server twin — verify the message string in this repo first).

**Verify**: `php -l` clean.

### Step 3: Tests + docs

Double-submit same payload/key → one row (second returns old row); different payload same key → 409; docs + openapi updated.

**Verify**: `Tests:` line green; Pint clean.

## Test plan

- New idempotency tests in `B2RequestTest.php`; migration reversibility proven, not just asserted.

## Done criteria

- [ ] Retry-safe filing; 409 on key reuse with different payload; migration reversible; docs + openapi updated; `plans/README.md` updated; Team B review requested

## STOP conditions

- Team B rejects the migration shape (rework per their note; do not merge unreviewed).
- Concurrent same-key race needs DB constraint beyond the unique index (report; the unique key IS the mechanism — verify with a two-connection test or report inability).
- Drift from excerpts.

## Maintenance notes

- The PWA sends the key after this ships (coordinate with sibling repo); until then the key is optional and old clients are unaffected.
