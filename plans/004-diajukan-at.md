# Plan 004: Expose `diajukan_at` in the request shape

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php docs/api/hris.md docs/api/openapi.json packages 2>/dev/null; git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php docs/api/hris.md docs/api/openapi.json`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P1 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: bug (contract gap) | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Clients cannot display or sort by when a request was filed — only head/HR decision times exist. The column exists (`created_at` orders `list()` at `:172` and `catatEvent` reads it at `:462`), the doc example (`docs/api/hris.md:363-373`) matches the omission, and the sibling frontend works around it with wrong "waiting since" displays. Additive, no break.

## Current state

- `shape()` (`HrisRequestService.php:194-209`) returns id/user/nama/jenis/dates/hari/alasan/lampiran fields/status/head_*/hrd_* plus `'berubah' => (int) $r->version` — no filing timestamp.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root docker exec -e DB_HOST -e DB_PORT -e DB_PASSWORD -e DB_LEGACY_PASSWORD lm-php php artisan test tests/Feature/Hris/B2RequestTest.php` | all pass incl. 1 new |
| Lint | `docker exec lm-php php -l <file>` + `vendor/bin/pint --test <files>` | clean |

## Scope

**In scope**: `shape()` (+1 field), `tests/Feature/Hris/B2RequestTest.php` (assert `diajukan_at` present and equals filing time), `docs/api/hris.md` (request-item contract + example), `docs/api/openapi.json` (request schema — verify how shapes are recorded there first; if the file has no per-shape schema section, document the field in `hris.md` only and note why).

**Out of scope**: sorting behavior changes, pagination (plan 014), frontend, migrations.

## Git workflow

- Branch: `advisor/004-diajukan-at`
- Commit style `feat(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Add the field

`'diajukan_at' => $r->created_at === null ? null : (int) $r->created_at->timestamp * 1000` (same idiom as the existing `catatEvent` line), placed next to the other `*_at` fields.

**Verify**: `php -l` clean.

### Step 2: Test + docs

Assert presence and ms value on a freshly filed request; update `docs/api/hris.md` contract + example; update `openapi.json` only if it records this shape (check first).

**Verify**: `Tests:` line green; Pint clean.

## Test plan

- New field-presence test; existing shape consumers (frontend types regenerate from openapi — no code change needed here).

## Done criteria

- [ ] `shape()` includes `diajukan_at`; test pins it; docs (+ openapi if applicable) updated; module suite green; `plans/README.md` updated

## STOP conditions

- `created_at` is null/unreliable for these rows (report; do not substitute another timestamp silently).
- Drift from excerpts.

## Maintenance notes

- The inbox "waiting since" display should migrate to this field once the frontend adopts it; reviewers should prefer `diajukan_at` over `tgl_mulai` for wait-time claims.
