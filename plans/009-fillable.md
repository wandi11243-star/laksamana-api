# Plan 009: Explicit `$fillable` on ledger and request models

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Models/`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: LOW | **Depends on**: none
- **Category**: security | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

All 40 Hris models declare `protected $guarded = []`. Current `create()`/`fill()` call sites pass explicit literal arrays (no live exploit), but one future `fill($request->validated())` on a ledger/status model becomes status, balance, or ownership tampering. Close the default-open door now, starting where the blast radius is money-adjacent.

## Current state

- E.g. `HrisPengajuan.php:19`, `HrisSaldoMutasi.php:19`: `protected $guarded = [];`. No `fill($in)`/`create($request->all())` found (verify again in Step 1).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Module suites | same `docker exec ... php artisan test tests/Feature/Hris/<File>` per touched area (Hris folder only if small, else the files that touch the 4 models: B2BalanceTest, B2RequestTest, UbahShiftTest, KoreksiAbsenTest, PengajuanKelola-ish) | all pass |
| Lint | `docker exec lm-php php -l` per file + `vendor/bin/pint --test` | clean |
| Guard grep | `grep -rn "guarded = \[\]" app/Modules/Hris/Models/ | head` | only non-priority models remain |

## Scope

**In scope**: `app/Modules/Hris/Models/` — priority first: `HrisSaldoMutasi`, `HrisPengajuan`, `HrisUbahShift`, `HrisKoreksiAbsen` (explicit `$fillable` covering every key the codebase writes — derive the list by grepping writes per model, do not guess); then the remaining 36 models in the same commit(s) if and only if the priority four stay green quickly — otherwise stop after the four and note the remainder as follow-up in your report.

**Out of scope**: call-site logic changes, other modules' models, frontend.

## Git workflow

- Branch: `advisor/009-fillable`
- Commit style `fix(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Prove no dynamic fill exists

Grep `->fill($|->create($request|::create($in` across `app/Modules/Hris`. If any dynamic fill exists, STOP and report it (that is an active hole, different plan).

**Verify**: clean grep → proceed.

### Step 2: Allowlist the four

For each model, list every attribute the codebase writes (grep `['attr' =>` + `->attr =` + fill arrays), set `$fillable` to exactly that set (keep `$guarded` removed, do not leave both).

**Verify**: focused suites green per model area.

### Step 3: Expand or stop

If green and quick, do the remaining models; else stop at four with a follow-up note.

**Verify**: guard grep shows only the accepted remainder; Pint clean.

## Test plan

- No new tests (behavior-preserving); existing module tests are the pin. If a write breaks, that test names the missing key — add it and note it.

## Done criteria

- [ ] Priority models allowlisted (or all 40); dynamic-fill grep clean; module suites green; `plans/README.md` updated

## STOP conditions

- A dynamic fill exists (active hole — report, do not quietly allowlist around it).
- A `$fillable` omission breaks a write that tests do not cover (report the call site; do not widen blindly).
- Drift from excerpts.

## Maintenance notes

- New models must declare `$fillable` from day one; reviewers should reject `$guarded = []`.
