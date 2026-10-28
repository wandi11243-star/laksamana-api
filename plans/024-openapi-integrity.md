# Plan 024: OpenAPI integrity (schema snapshots + menu/news + wider check)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- docs/api/openapi.json tools/openapi-check.php docs/api/menu.md docs/api/news.md docs/api/hris.md`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: LOW | **Depends on**: plans/004-diajukan-at.md (request shape change must be reflected in the snapshot)
- **Category**: docs | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`docs/api/openapi.json` (394 KB, hand-maintained) is the machine contract the sibling repo code-gens TS types from, but CI's `openapi-check.php:19,69-111` only compares route+method for 4 prefixes — schemas, required fields (e.g. newly required `berubah`), and error codes are invisible. It also omits `menu`/`news` entirely though the homepage depends on them (`docs/api/menu.md`, `news.md` exist; zero paths under menu/news in the JSON).

## Current state

- `tools/openapi-check.php` scoped to 4 prefixes; 160 paths in JSON vs 23 `app/Modules/*/routes/v1.php` files; sibling `packages/api` generates from this file.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Check | `docker exec lm-php php tools/openapi-check.php` | exit 0 (after backfill) |
| Unit | `docker exec lm-php php artisan test --testsuite=Unit` | all pass incl. new snapshot test |
| Lint | `docker exec lm-php php -l <files>` | clean (Pint n/a for JSON — keep formatting stable/minimal diff) |

## Scope

**In scope**: extend `openapi-check.php` prefixes (warn-first mode for the newly covered modules: report-but-don't-fail on first run, then backfill); add `menu`/`news` paths (from `docs/api/menu.md|news.md` + routes, verify against controllers); add a Pest snapshot asserting each V1 hris response shape against `openapi.json` components (starting with request/balance shapes incl. plan 004's `diajukan_at`); `docs/api/hris.md` cross-links.

**Out of scope**: code generator adoption, frontend type regen (sibling repo), other modules' backfill beyond menu/news (record as follow-ups after warn-first output).

## Git workflow

- Branch: `advisor/024-openapi-integrity`
- Commit style `docs(api): ...` with check output. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Warn-first extension

Extend prefixes; run — collect the drift list without failing.

**Verify**: drift list in report → proceed.

### Step 2: Backfill menu/news + hris snapshot test

Add the missing paths (verify each against its controller); add the hris shape snapshot test.

**Verify**: check exit 0; Unit green.

## Test plan

- Snapshot test is the pin; the check itself runs in CI already.

## Done criteria

- [ ] No undocumented hris/menu/news V1 paths; shape snapshot green; `plans/README.md` updated

## STOP conditions

- Backfill surfaces a route whose controller behavior contradicts its `docs/api/*.md` (report; do not rewrite the controller here).
- `openapi.json` has no components section to extend (document shapes in `*.md` only, note why).
- Drift from excerpts.

## Maintenance notes

- New V1 routes must land in `openapi.json` in the same PR; reviewers should treat a missing path as a failing check.
- `berubah`-style required-field additions are exactly the drift class this now catches.
