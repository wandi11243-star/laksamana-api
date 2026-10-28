# Plan 014: Paginate the unbounded Hris lists (compat defaults)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php app/Modules/Hris/Http/V1/HrisRequestController.php docs/api/hris.md docs/api/openapi.json`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: LOW | **Depends on**: plans/004-diajukan-at.md (shape gains `diajukan_at`; sort key for the paged list)
- **Category**: perf | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`list()` caps at 500 rows with no paging params (`HrisRequestService.php:170-192`, controller `:31-46` validates only `user/status/jenis`); the same `limit(500)`/`limit(200)` pattern repeats across attendance/score/discipline/recruitment/onboarding. Response payloads grow to 500 fully-shaped rows; no client can ask for a page.

## Current state

- Precedent in-repo: `HrisRosterEventService.php:62-64` + `aktivitas()` returns `{data, meta:{total,page,per_page}}`.
- The `GET /hris/requests` envelope today is a bare list — changing it breaks the PWA. Coordinate via additive params + compat default.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern: `php artisan test tests/Feature/Hris/B2RequestTest.php` | all pass incl. new paging tests |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `GET /hris/requests` list only (service `list()` + controller validation + shape unchanged): additive `page/per_page` (default `per_page=500` = today's cap, preserving the exact current response shape when params are absent); `meta` included only when paging params are present (document both shapes). Tests + `docs/api/hris.md` + `openapi.json` request schema.

**Out of scope**: other `limit(500)` endpoints (follow-up plans, same pattern), envelope redesign, frontend.

## Git workflow

- Branch: `advisor/014-requests-paging`
- Commit style `feat(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Additive paging

`page` (min 1), `per_page` (1..500, default 500). Absent params → byte-identical response to today (prove with a test asserting the legacy shape has no `meta` key).

**Verify**: existing tests pass unmodified.

### Step 2: Meta + docs

`meta:{total,page,per_page}` when params present; order stable (`diajukan_at` from plan 004, fallback `created_at`); document both shapes + update `openapi.json` paths for `GET /hris/requests` (paths+params only, matching the checker's scope).

**Verify**: new paging tests (page 2 contents, total, compat default); `Tests:` line green.

## Test plan

- Compat test (no params → legacy shape, no meta) + paging tests. Pattern: existing list tests in `B2RequestTest.php`.

## Done criteria

- [ ] Absent params = byte-identical legacy response; paging works + total correct; docs + openapi updated; `plans/README.md` updated

## STOP conditions

- Any existing consumer test breaks on shape (revert to pure-additive; report).
- `openapi.json` has no per-path params section to extend (document in hris.md only, note why).
- Drift from excerpts.

## Maintenance notes

- New list endpoints must ship paged from day one with `{data, meta}`; reviewers should reject new `limit(N)`-without-page lists. Other `limit(500)` endpoints are tracked follow-ups using this exact pattern.
