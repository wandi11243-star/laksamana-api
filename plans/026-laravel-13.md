# Plan 026: Laravel 13 upgrade with parity gate

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- composer.json composer.lock config/`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: MED | **Depends on**: plans/025-supply-patch.md (start from a clean v12.70 tree)
- **Category**: migration | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

v12 bug fixes ended Aug 2026 and security fixes lapse Feb 2027; v13 needs PHP ≥ 8.3 (runtime already 8.4). The longer v13 drifts, the bigger the upgrade bill — and every month of drift is a month closer to running an unpatched framework for HR/payroll-adjacent data.

## Current state

- Post-025 tree: `laravel/framework ^12.0` at latest v12.70.x; `php: ^8.2` floor.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Update | `composer update laravel/framework --with-dependencies` (allow v13 per plan) | resolves v13 |
| Unit | `php artisan test --testsuite=Unit` (lm-php pattern) | green |
| Module suites | Hris folder + 2 highest-churn modules' folders (check `git log --oneline -30 --stat` for churn) | green |
| Parity | `node tools/parity/parity.mjs <touched-legacy-modules>` for any module whose legacy surface changed (likely none — else STOP, see below) | N/N identical |
| Routes | `php artisan route:list --path=api/v1 \| head` | exit 0 |

## Scope

**In scope**: `composer.json` (`laravel/framework: ^13.0`, `php: ^8.3`), regenerated lockfile, mechanical fallout fixes (config keys, removed helpers — Laravel 13 release notes as checklist, verify each item).

**Out of scope**: feature changes, legacy behavior changes (any parity diff = STOP and report, do not "fix" legacy to match the new framework).

## Git workflow

- Branch: `advisor/026-laravel-13`
- One commit for the bump, one per fallout fix. Commit style `chore(deps): ...`. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Read the v13 upgrade guide checklist against this repo (config, helpers, middleware signatures)

**Verify**: checklist in report → proceed.

### Step 2: Bump + fallout

Composer update, fix only what the guide demands.

**Verify**: Unit + module suites green.

### Step 3: Parity gate for legacy surfaces

If any legacy wire shape changed, STOP and report the diff (do not adjust legacy to the framework).

**Verify**: parity N/N where applicable; `route:list` exit 0.

## Test plan

- Unit + touched module folders + parity where legacy is reachable. No new tests (upgrade, not behavior).

## Done criteria

- [ ] v13 running; Unit + module suites + parity green; `plans/README.md` updated

## STOP conditions

- Legacy parity breaks (report the exact case).
- A dependency has no v13-compatible release (report; pin back and mark BLOCKED with the package name).
- Drift from excerpts.

## Maintenance notes

- After this, the Feb 2027 security deadline is cleared; resume normal patch cadence.
- Schedule: land this quarter per audit prioritization.
