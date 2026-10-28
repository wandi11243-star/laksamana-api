# Plan 022: Deduplicate the Hris request-flow triplets

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisRequestService.php app/Modules/Hris/Services/HrisKoreksiAbsenService.php app/Modules/Hris/Services/HrisUbahShiftService.php app/Support`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P3 | **Effort**: M | **Risk**: LOW-MED | **Depends on**: plans/011-status-consts.md (triplet uses the consts; stack conceptually if landed)
- **Category**: tech-debt | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Proven drift (plan 001's version/note gaps landed in 2 of 3 places): `s()` copy-pasted in 38 files, `antreanKepala()` ×3, `karyawanAktif()` ×3 with slightly different messages, `assertBolehPutus()` ×2 near-identical, `defs()/potret()` twins. The next semantic fix will land in 2 of 3 again.

## Current state

- Triplets confirmed at: `HrisKoreksiAbsenService.php:460-477` vs `HrisUbahShiftService.php:411-428` (assertBolehPutus); `:517` vs `:611,627` (defs/potret); `antreanKepala` at request `:512`, koreksi `:226`, ubah-shift `:246`; `karyawanAktif` at koreksi `:500`, ubah-shift `:594`, profil (same name, different messages).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Module suites | same docker pattern: `php artisan test tests/Feature/Hris/B2RequestTest.php tests/Feature/Hris/UbahShiftTest.php tests/Feature/Hris/KoreksiAbsenTest.php` | all pass after each move |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: one `HrisRequestGuard` trait or abstract `HrisFlowService` + one `App\Support\Str::s`-equivalent; move `s/hangatkanNama/karyawanAktif/antreanKepala/assertBolehPutus/defs` triplets (parameterized by model class + status consts); `karyawanAktif` message differences: unify to ONE wording (check the three messages; if user-visible copy differs per flow, STOP and keep three wrappers with distinct messages delegating to one core).

**Out of scope**: plan 012's resolver (complementary, not overlapping — guard is per-flow boilerplate, resolver is head identity), other modules, frontend.

## Git workflow

- Branch: `advisor/022-flow-triplets`
- One commit per moved triplet. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: `s()` + `hangatkanNama` first (lowest risk)

Move, run the three suites.

**Verify**: green → proceed.

### Step 2: Guards + queues

`assertBolehPutus` (after resolving message differences), `antreanKepala`, `karyawanAktif`, `defs/potret`.

**Verify**: green after each move.

## Test plan

- No new tests (existing suites pin semantics; moves are pure).

## Done criteria

- [ ] One implementation per triplet; suites green; `plans/README.md` updated

## STOP conditions

- User-visible message differences cannot be unified (keep wrappers, note it).
- Any suite reds that is not a missing import (revert that move; report).
- Drift from excerpts.

## Maintenance notes

- New request-like flows must extend the shared base; reviewers should reject a fourth copy.
