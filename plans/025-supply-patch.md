# Plan 025: Supply hygiene (framework patch, drop sail)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- composer.json composer.lock`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: migration | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Locked `laravel/framework v12.69.2` sits one patch behind its own line (v12.70.x) on a branch that gets security fixes only until Feb 2027; and `laravel/sail` is required but the repo documents `php artisan serve`, with no compose file — misleading onboarding surface and needless install weight.

## Current state

- `composer.json:9,12`: `php: ^8.2`, `laravel/framework: ^12.0`; `composer.json:19`: `laravel/sail: ^1.41`; `composer.lock:1298`: v12.69.2.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Update | `composer update laravel/framework --with-dependencies` (in a worktree copy — see Scope) then `php artisan test --testsuite=Unit` via the lm-php pattern | Unit green |
| Verify | `php artisan route:list --path=api/v1 2>&1 \| head -3` | exit 0 |

## Scope

**In scope**: `composer.json` (patch bump `^12.0` stays; remove `laravel/sail`), regenerated `composer.lock`.

**Out of scope**: v13 upgrade (plan 026), any source change (if the patch breaks code, STOP and report — do not fix forward here), CI config.

## Git workflow

- Branch: `advisor/025-supply-patch`
- Commit style `chore(deps): ...`. Do NOT push or open a PR. Work only in the provided worktree.
- NOTE: composer must run with network + PHP with all extensions; if `composer update` cannot run in the container (no network/composer binary), STOP and report — do NOT hand-edit `composer.lock`.

## Steps

### Step 1: Grep sail references

`grep -rn "sail" --include="*.php" --include="*.md" --include="*.yml" --include="*.json" . | grep -v vendor | grep -v composer.lock` excluding `composer.json` itself. Any real usage → STOP and report.

**Verify**: clean → proceed.

### Step 2: Patch + prune

`composer update laravel/framework --with-dependencies` (accepts latest v12.70.x only — if it proposes v13, STOP, pin explicitly and report), then `composer remove laravel/sail --dev`.

**Verify**: Unit suite green; `route:list` exit 0; lockfile diff touches only the intended packages (plus unavoidable transitive pins — list them in the report).

## Test plan

- Unit suite is the pin (DB-free, fast). No new tests.

## Done criteria

- [ ] Framework on latest v12.70.x; sail gone; Unit green; `plans/README.md` updated

## STOP conditions

- Composer cannot run in this environment (report; do not hand-edit the lockfile).
- Patch proposes v13 or breaks code (report; v13 is plan 026).
- Drift from excerpts.

## Maintenance notes

- Patch cadence: check monthly until the v13 migration (plan 026) lands before Feb 2027.
