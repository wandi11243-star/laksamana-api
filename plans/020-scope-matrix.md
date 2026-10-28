# Plan 020: Scope-matrix and roster-notice characterization tests

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisLingkup.php app/Modules/Hris/Services/HrisRequestService.php tests/Feature/Hris`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P2 | **Effort**: M | **Risk**: LOW | **Depends on**: plans/012-head-resolver.md (same scope code; stack conceptually if landed — pins must match the resolver's behavior)
- **Category**: tests | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Division-scoped authorization is the server-side security boundary, yet only happy paths are tested (`RosterKelengkapanTest.php:31-44`, `RekapAbsensiTest.php:42-87`, `B1ScopeTest.php:65-78`): no two-division head, headless division, empty/unreadable roster fallback (`sendiri`), NONSHIFT, self-request visibility in `antreanKepala`, or division-filtered `daftarPengguna`. The roster-notice deadline logic (lewat/sebelum tenggat, `selesai` cleared by `simpan`) is likewise unpinned.

## Current state

- `HrisLingkup.php:76-137` (`scopeUsers`/`assertMayDecide`/`assertCanSee` over `divisionMemberIds` + `rosterWithDivisi`); `HrisRequestService.php:512-532` (per-row `antreanKepala` filter); `:148-177` (`daftarPengguna`); `HrisRosterService.php:188-196` (`simpan` clears `selesai`).

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Focused tests | same docker pattern on the scope/roster suites you extend (B1ScopeTest + roster/rekap/perhatian files) | all pass incl. new matrix |
| Lint | `php -l` + Pint | clean |

## Scope

**In scope**: test files only — matrix over (peran × divisi × roster-state) for `scopeUsers`/`antreanKepala`/`daftarPengguna` (two-division head, headless division, empty roster → `sendiri` fallback, NONSHIFT, own-request visibility, other-division invisibility) + roster-notice deadline cases (before/after `mulai`, past `tenggat`, divisi done vs not, `simpan` clearing `selesai`, `peringatanBulan` streak/gap wording). Mirror existing fixtures; `HrisPerhatianService::untuk()` already accepts time injection — use it.

**Out of scope**: production behavior (failing pin = STOP with evidence), other files.

## Git workflow

- Branch: `advisor/020-scope-matrix`
- Commit style `test(hris): ...` with `Tests:` line. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: Fixture recon

Confirm seedable states (second divisi + head, headless divisi, empty roster mock, NONSHIFT user).

**Verify**: list → proceed; unseedable axis = STOP for that axis only.

### Step 2: Write the matrix

Table-driven where the harness allows; Indonesian case names.

**Verify**: full focused `Tests:` lines green.

## Test plan

- Matrix pins; no harness changes.

## Done criteria

- [ ] Scope fallbacks + notice deadlines pinned; no production files touched; suites green; `plans/README.md` updated

## STOP conditions

- A pin fails on current behavior (file the case; do not fix).
- A roster state cannot be seeded (report; continue the rest).
- Drift from excerpts.

## Maintenance notes

- Plan 012's resolver must keep this matrix green; it is the security-boundary contract.
