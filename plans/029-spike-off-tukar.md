# Spike 029: OFF and TUKAR request types (design)

> **Executor instructions**: This is an investigation + design spike, not a build. Do NOT change production code. Confirm the phase-1 boundary, map the two flows' semantics, and write the report. Then update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: confirm `docs/modules/hris.md:21` ("later OFF, TUKAR"), `L1` phase scope (`docs/modules/hris.md:78`), `HrisRequestController.php:50-57` (phase-1 set only).
> On mismatch, treat it as a STOP condition.

## Status

- **Priority**: P2 (spike) | **Effort**: M (investigation) | **Risk**: LOW (no code changes) | **Depends on**: none
- **Category**: direction | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Until OFF and TUKAR land, crew/HR straddle HRIS plus the legacy Jadwal panel for two request kinds through the Jan–Feb 2027 Talenta parallel window; TUKAR (a two-cell roster swap) is the most error-prone flow to leave manual. Owner questions (semantics, approval chain) gate any build.

## Current state (verify each)

- `HrisRequestService::assertJenis` + controller validation accept only CUTI/PH/IZIN.
- OFF semantics: read the legacy Jadwal OFF flow (spec in `../laksamana-office` — READ-ONLY, do not edit; cite `lib_*.php` paths) + `HrisRosterService` cell model.
- TUKAR: two-cell swap across the legacy/core write-back boundary; `rekonsiliasiJadwal` (`HrisHarianService.php:124-156`) covers retry semantics — determine whether swap-partial states are covered or new.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Verify | `grep -rn "OFF\|TUKAR" app/Modules/Hris/Services/HrisRequestService.php \| head` | phase-1 only |
| Lint | n/a (no code changes) | — |

## Scope

**In scope**: report `plans/029-off-tukar-spike-report.md` — OFF cell semantics draft, TUKAR two-cell transaction sketch (lock order, partial-state handling, replay), approval-chain recommendation (same Kepala→HRD two-step or single-step, with reason), balance interplay (does OFF consume anything?), explicit non-goals.

**Out of scope**: any production edit, migration, frontend.

## Git workflow

- Branch: `advisor/029-spike-off-tukar`
- Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Legacy spec pass

Read the legacy OFF/TUKAR flows as spec (paths + behavior summary in report).

**Verify**: spec citations → proceed.

### Step 2: Write the report

Semantics + transaction sketch + chain recommendation + balance note + owner questions (each with recommendation + cost-of-wrong) + explicit non-goals.

**Verify**: decision-ready (owner answers without reading code).

## Done criteria

- [ ] Report exists with chain recommendation and transaction sketch; no production files touched; `plans/README.md` updated

## STOP conditions

- OFF/TUKAR already partially modeled somewhere (report with evidence instead of designing).
- Drift from excerpts.

## Maintenance notes

- Building before the ⏳ contract answers risks leave-balance rework — sequence after spike 031's answers or explicitly accept rework.
- antislop: n/a (no UI in this spike; keep report prose Indonesian-friendly where user-facing copy is drafted).
