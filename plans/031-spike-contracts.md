# Spike 031: Contracts module shape (design, mentor-gated)

> **Executor instructions**: This is an investigation + design spike, not a build. Do NOT change production code. Resolve what can be resolved from the repo, keep the four ⏳ questions open for the mentor, and write the report. Then update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: confirm `docs/modules/hris.md:250-254` (proposal + 4 questions), `perhatian[]` contract-gating note (`:237`), quota TODO (`docs/api/hris.md:387-388`).
> On mismatch, treat it as a STOP condition.

## Status

- **Priority**: P2 (spike) | **Effort**: M (investigation) | **Risk**: LOW (no code changes) | **Depends on**: none
- **Category**: direction | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Without contracts, the 12-day annual rule stays a manual grant, probation is unenforced, and the one `perhatian[]` kind that prevents understaffing surprises (expiry) cannot exist before the Mar 2027 Talenta cutoff. Strategy call belongs to the maintainer; this spike makes it decision-ready.

## Current state (verify each)

- Proposed `hris_kontrak(user_id, urutan, jenis PROBATION/PKWT/PKWTT, mulai, selesai, akhir_probation, berkas)` + 4 open questions at `docs/modules/hris.md:250-254`.
- Mentor-grilling format precedent: 2026-10-15/10-20/10-24 sessions.
- Quota currently manual (`DefaultCutiEntitlement` + TODO(mentor)).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Verify | `grep -rn "kontrak" app/Modules/Hris/Services/HrisKaryawanService.php docs/modules/hris.md \| head` | proposal location confirmed |
| Lint | n/a (no code changes) | — |

## Scope

**In scope**: report `plans/031-contracts-spike-report.md` — shape proposal (table, states, transitions), how quota/probation/expiry-notice consume it, migration sketch behind a feature gate (NO migration executed), the 4 mentor questions each with a recommendation + cost-of-wrong + what breaks if guessed, explicit non-goals (no PWA surface, no payroll rates).

**Out of scope**: any production edit or migration; owner/mentor answers (they come after).

## Git workflow

- Branch: `advisor/031-spike-contracts`
- Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Shape proposal

Table draft + state machine + consumers (quota rule sketch, probation check points, expiry `perhatian[]` trigger).

**Verify**: every consumer traced to an existing call site or marked new → proceed.

### Step 2: Write the report

Four questions decision-ready (recommendation + cost-of-wrong each); sequencing (gate first, PWA later); what happens each month of delay (parallel-pay-period risk).

**Verify**: a maintainer can answer without reading code.

## Done criteria

- [ ] Report exists and is grilling-ready; no production files touched; `plans/README.md` updated

## STOP conditions

- Contracts already partially modeled somewhere (report with evidence instead of designing).
- Drift from excerpts.

## Maintenance notes

- Do NOT build on guesses — HIGH risk path; the follow-up build plan waits for mentor answers.
- Cheapest path remains one grilling session in the 2026-10-15 format.
