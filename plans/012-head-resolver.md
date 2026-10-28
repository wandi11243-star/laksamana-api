# Plan 012: Single head-resolver for HRIS queues and scopes

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisLingkup.php app/Modules/Hris/Services/HrisDivisiService.php app/Modules/Hris/Services/HrisKoreksiAbsenService.php app/Modules/Hris/Services/HrisUbahShiftService.php app/Support/Divisi.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: MED | **Depends on**: plans/011-status-consts.md (use the consts; stack conceptually — rebase onto it if landed)
- **Category**: tech-debt | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

One policy ("head of the requester's division decides, never self") is implemented twice with different keys and subtly different self/HR-fallback rules: Path A (`Support/Divisi.php:124-144` headMap, division *codes* via HeadDirectory → `HrisLingkup:50-59` → `antreanKepala/assertHeadStep :512-556`) vs Path B (`HrisDivisiService:69-94` id-keyed map + `OfficeAccess::isModuleAdmin` → both `assertBolehPutus` copies `:460-485`/`:411-436`). A head-mapping change must land in both or queues silently mis-route. This is the structural parent of the version/note drift.

## Current state

- Both paths read; `OfficeAccess.php:156-164` re-delegates to `Divisi`, so three classes answer "who is head" two ways keyed two ways.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Module suites | same docker pattern: `php artisan test tests/Feature/Hris` (whole Hris folder this once — the change touches every queue/scope check; still never the full suite) | all pass |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: one resolver (new `HrisHeadResolver` or extended `HrisDivisiService`) exposing both `headDivisiKodes()` and `headDivisiIds()` from ONE query; `HrisLingkup` head methods + both `assertBolehPutus` copies delegate to it; delete the duplicate. Method signatures kept.

**Out of scope**: semantics changes (same heads, same fallbacks — pure consolidation), other modules, frontend.

## Git workflow

- Branch: `advisor/012-head-resolver`
- Commit style `refactor(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Confirm the key question

Determine whether codes and ids map 1:1 for kantor divisi (read `HeadDirectory` + divisi tables). If they do NOT map cleanly, STOP and report the mismatch table (owner callout needed) instead of forcing one key.

**Verify**: mapping note in report → proceed.

### Step 2: Single resolver, delegate both paths

One query, two views; keep all public method signatures; delete duplicated logic.

**Verify**: `tests/Feature/Hris` whole folder green.

### Step 3: Scope matrix spot-check

Run the lingkup/scope-related tests explicitly (B1ScopeTest + roster/rekap scope tests) and note results.

**Verify**: green; Pint clean.

## Test plan

- Existing Hris suites pin behavior (no new tests required; add one only if a fallback branch lacks coverage and is touched).

## Done criteria

- [ ] One head query, two key views; no duplicated head logic; Hris folder suite green; `plans/README.md` updated

## STOP conditions

- Codes↔ids do not map cleanly (owner callout — report, do not pick silently).
- Any queue mis-routes in tests (revert that hunk; report).
- Drift from excerpts.

## Maintenance notes

- All future head/scope questions go through the resolver; reviewers should reject new parallel head maps.
- Record the codes-vs-ids decision in the plan report for the follow-up audit.
