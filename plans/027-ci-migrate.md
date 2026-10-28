# Plan 027: CI database smoke (migrate every connection)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- .github/workflows/ci.yml database/migrations docs/deploy.md`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: S-M | **Risk**: LOW | **Depends on**: none
- **Category**: dx | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Migrations run only on `core` locally and CI is MySQL-free by design, so a migration that breaks on a second connection (or on rollback) surfaces at deploy to `api./dev-api.laksamanamuda.id`, never in a PR. A cheap ephemeral-MySQL job closes the hole without importing the PII dataset problem (no data needed — schema only).

## Current state

- 66 migration files, single flat track; `docs/deploy.md` presumably runs migrate at deploy (verify first — if deploys do NOT auto-run migrations, note it and still add the CI check).
- `.github/workflows/ci.yml:1-8` — no MySQL service, deliberate.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Validate YAML | `python3 -c "import yaml,sys; yaml.safe_load(open('.github/workflows/ci.yml'))"` (or equivalent) | parses |
| Lint | n/a (no PHP changed) | — |

## Scope

**In scope**: `.github/workflows/ci.yml` (new job: `mariadb` service, empty `core` + all module DBs, `php artisan migrate` per every configured connection, `migrate:rollback --step=1` smoke, all exit 0). New `tools/` helper only if the yaml gets unwieldy.

**Out of scope**: seed data, Feature suite in CI (explicitly deferred to issue #9), production deploys, migration content changes.

## Git workflow

- Branch: `advisor/027-ci-migrate`
- Commit style `ci: ...`. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Confirm deploy behavior

Read `docs/deploy.md` migrate section: does deploy auto-run migrations per connection? Record the answer (it decides whether this job mirrors deploy or merely lints schema).

**Verify**: answer in report → proceed.

### Step 2: Add the job

MariaDB service (pin 10.11 to match local/prod), create empty DBs, migrate every connection from `config/database.php` programmatically (loop connections, never hardcode the list), rollback smoke.

**Verify**: yaml parses; job definition reviewed line-by-line in report (cannot run Actions here — say so explicitly).

## Test plan

- No repo tests (CI-only change); the job itself is the check. Validate yaml syntax + command correctness by reading.

## Done criteria

- [ ] CI has a schema-migration job covering every connection + rollback smoke; `plans/README.md` updated

## STOP conditions

- The Actions runner images available to this repo cannot run a MariaDB service (report the constraint).
- Drift from excerpts.

## Maintenance notes

- New connections (new modules) are picked up automatically by the loop; reviewers should check the loop, not the list.
- When issue #9's anonymised dataset lands, extend this job with the Feature suite — that is a separate plan.
