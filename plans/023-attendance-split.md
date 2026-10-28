# Plan 023: Split HrisAttendanceService (characterization first)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisAttendanceService.php tests/Feature/Hris/B1*.php`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P3 | **Effort**: L | **Risk**: MED | **Depends on**: plans/001-red-test-gate-backend.md — no; this repo's gate is plan 030's red-test equivalent: run the B1 suites green first (see Step 0). No plan dependency.
- **Category**: tech-debt | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

`HrisAttendanceService.php` (1651 lines / 41 methods) mixes punches, queues, faces, calibration, riwayat, and meToday. Every attendance change traverses one file with interleaved concerns — maximum merge-conflict surface on the most-churned HRIS area. (Sister god-services in Konten/Dw/Ticketing/Jadwal are explicitly out of scope; this plan covers only the Hris attendance service that the current feature work touches.)

## Current state

- Single class; Marketing's `MarketingRecords/*State/*Queries/*Files` split is the in-repo template to mirror.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Baseline | same docker pattern: `php artisan test tests/Feature/Hris/B1PunchTest.php tests/Feature/Hris/B1RiwayatTest.php tests/Feature/Hris/B1FaceCekTest.php` (plus face/kalibrasi suites you touch) | all pass BEFORE any move |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: `HrisAttendanceService.php` → composition root + extracted units (punches / queues / faces+kalibrasi / riwayat+meToday), mirroring the Marketing split naming; characterization tests added to the B1 files first.

**Out of scope**: behavior or copy changes (pure moves; any intentional change is a separate plan), other god services (recorded follow-ups, not this plan), frontend.

## Git workflow

- Branch: `advisor/023-attendance-split`
- One commit per extracted unit. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 0: Green gate

Run the B1 attendance suites green on the unmodified tree. If red, STOP and report (do not refactor under a red suite).

**Verify**: baseline `Tests:` lines recorded → proceed.

### Step 1: Characterization tests

Pin current punch/queue/faces/riwayat behavior per concern area (extend B1 files; new cases only where moves will cross).

**Verify**: new tests green on unmodified code → proceed (this is the safety net; do not extract with red tests).

### Step 2: Extract unit by unit

Move code unchanged, update imports, keep the service as composition. After each move: focused suites green.

**Verify**: green after every commit; `tsc`-n/a; Pint clean.

## Test plan

- Characterization tests are the deliverable's core; extraction adds no behavior tests.

## Done criteria

- [ ] Service is composition + wiring only; units co-located; characterization green before AND after; module suites green; `plans/README.md` updated

## STOP conditions

- Characterization exposes ambiguous behavior (report; extract only unambiguous units).
- Any move changes behavior (revert that commit; report).
- Drift from excerpts.

## Maintenance notes

- Future attendance work goes in units; reviewers should reject new concerns in the composition root.
- Konten/Dw/Ticketing/Jadwal splits remain tracked follow-ups with this plan as the pattern.
