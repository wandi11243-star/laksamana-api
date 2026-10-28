# Spike 031 report: Contracts module shape (mentor-gated design)

> Investigation + design only. No production code touched, no migration
> executed. All four ⏳ questions stay OPEN for the HR mentor — the
> recommendations below are the spike's, not decisions. Do NOT build on
> guesses (HIGH risk path); the follow-up build plan waits for mentor answers.

## Drift check (spike brief § Drift check — PASS)

- `docs/modules/hris.md:250-254` — proposal
  `hris_kontrak(user_id, urutan, jenis PROBATION/PKWT/PKWTT, mulai, selesai,
  akhir_probation, berkas)` + 4 questions present, unchanged.
- `docs/modules/hris.md:237` — "Contract-expiry notices follow once
  contracts exist (⏳)" present.
- `docs/api/hris.md:387-388` — "Annual leave quota is the `jatahCuti`
  setting (default 12), granted manually by HR — TODO(mentor) for the
  per-contract rule" present.
- STOP condition 1 (contracts already partially modeled): NOT triggered —
  `grep hris_kontrak` hits only this proposal line and the Pending bullet;
  no table, model, route, or service exists. The only contract-shaped data
  today is two single-date columns on `hris_karyawan`
  (`akhir_percobaan`, `akhir_kontrak`).
- Quota seam confirmed: `CutiEntitlement` interface +
  `DefaultCutiEntitlement` (settings value, same for everyone) with
  `TODO(mentor)` markers in `CutiEntitlement.php`,
  `DefaultCutiEntitlement.php`, `HrisSettingsService.php:47` (B7),
  `HrisBalanceService.php:323`.

## Shape proposal

### Table draft: `hris_kontrak` (db `core`, ADR-0007 tech columns)

| Column | Type | Notes |
|---|---|---|
| `id` | ulid PK | like every `hris_*` table |
| `user_id` | string(64), index | legacy User id (identity still legacy, ADR-0012 pattern) |
| `user_ulid` | ulid nullable | forward-compat, like sibling tables |
| `urutan` | integer | 1 = first contract; UNIQUE(`user_id`, `urutan`) |
| `jenis` | enum `PROBATION`/`PKWT`/`PKWTT` | per proposal; see Q2 for why PROBATION may die |
| `mulai` | date | contract start; CUTI anniversary anchor (pending Q3) |
| `selesai` | date nullable | NULL = PKWTT open-ended |
| `akhir_probation` | date nullable | only meaningful on `urutan = 1` (pending Q2) |
| `berkas` | string nullable | signed-contract file path (storage path, never PII in filename) |
| `status` | enum `AKTIF`/`SELESAI`/`DIBATALKAN`, default `AKTIF` | only one AKTIF row per user (partial-unique or service-guarded) |
| tech | `created_by/updated_by/version/timestamps/softDeletes` | ADR-0007 standard |

Checks: `selesai IS NULL OR selesai >= mulai`;
`akhir_probation IS NULL OR (mulai <= akhir_probation)`;
`jenis = 'PKWTT' OR selesai IS NOT NULL` (a PKWT must end).
No FK to `user` (legacy identity, same as `hris_karyawan`).

### State machine (one row per contract period; history is rows, not edits)

```
             ┌──────────┐  mulai reached   ┌────────┐
             │ DRAFT*   │ ───────────────▶ │ AKTIF  │
             └──────────┘                  └───┬────┘
                       *optional; HR may     │ selesai passed / HR closes
                       pre-enter next        ▼
                       contract          ┌─────────┐
                                         │ SELESAI │
                                         └─────────┘
  AKTIF ──(HR corrects a mis-entry)──▶ DIBATALKAN (never hard-deleted;
  audit via hris_audit like karyawan_*; a replacement row keeps urutan)
```

- Only one `AKTIF` per `user_id`. A renewal = new row `urutan+1`
  (PKWT→PKWT, PKWT→PKWTT, or PROBATION→PKWT — see Q2).
- Probation is a *phase inside* `urutan = 1`, not a freestanding lifecycle:
  while `today <= akhir_probation` the person is "in probation" whatever
  `jenis` says. LULUS/GAGAL is recorded by HR decision, not a column —
  GAGAL = exit flow (`alasan_keluar`, existing `keluar`), LULUS = nothing
  (the date just passes). No probation state column needed.
- Expiry does not auto-exit anyone: `selesai` passing flips nothing by
  itself; it only feeds the `perhatian[]` trigger and an HR worklist.
  Auto-deactivation would strand roster cells and punches — E9-style
  explicit HR exit stays (`KONTRAK_HABIS` already exists in
  `ALASAN_KELUAR`).

### Consumers — every one traced to a call site or marked NEW

| # | Consumer | Today (call site) | With contracts |
|---|---|---|---|
| C1 | Quota display | `HrisBalanceController::mine/index` → `CutiEntitlement::jatahTahunan` → `DefaultCutiEntitlement` (settings `jatahCuti`, `HrisSettingsService.php:48`) | NEW `KontrakCutiEntitlement` implementing the same interface: quota from the active contract row (L7 rule); falls back to settings when the user has no contract rows (backfill gap). Interface swap in `HrisServiceProvider.php:31`, one line. |
| C2 | Annual grant | `HrisBalanceController::adjust` → `HrisBalanceService::adjust/earn` (`sumber_tipe PENYESUAIAN`) — manual HR grant, the thing L7 calls manual | Grant-on-event: `earn(user, CUTI, 12, 'KONTRAK', kontrakId, mulai, kedaluwarsa=anniversary)` on contract start/anniversary. CUTI batches gain `kedaluwarsa` (today they are NULL — `adjust()` passes NULL for CUTI, `:220`); the existing `hanguskan`/FIFO machinery then enforces "remainder expires" with zero new code. Idempotent per (`KONTRAK`, kontrakId) — double-grant safe. |
| C3 | Balance gate at filing | `HrisRequestService::create` (`:147` `saldo_kurang` check) | Unchanged shape; the *amount* it checks against becomes contract-driven via C1/C2. |
| C4 | Deduction at approval | `HrisRequestService` approve path (`:343` `gunakan()`) + `syncCutiJadwalLama` (`:635`) | Unchanged; FIFO already handles expiring CUTI batches once C2 sets `kedaluwarsa`. |
| C5 | Probation enforcement | NEW — grep confirms **zero** probation/contract checks in `HrisRequestService` today (only a `HrisKaryawan` read for Divisi at `:438`). L7's "probation 2 months at start of first contract" is currently unenforced. | Checkpoints (all NEW, all one predicate `dalamProbation(user, tanggal)`): (a) `create()` — refuse CUTI filed inside probation (pending Q2: refuse vs allow-unpaid-IZIN); (b) approve path — re-check (probation can start while a request waits); (c) crew-facing `ringkas()` — show "CUTI aktif mulai {tanggal}" so refusal is never a surprise. |
| C6 | Expiry `perhatian[]` | `HrisPerhatianService::untuk()` — 6 kinds + roster kind; contract notices explicitly deferred (`hris.md:237`). NEW kind. | NEW 7th kind `kontrak_habis`: crew sees "Kontrak berakhir {tgl}" ≤30d + `tingkat penting` ≤7d (`layar /profil` — no new PWA surface, reuse existing screens); HR/heads see one aggregated item listing their scope's expiring contracts (reuse `/kelola/karyawan` screen). Follows the existing computed-on-request pattern (no push, no scheduler — same as kinds 1–6). This is the understaffing-surprise preventer. |
| C7 | Onboarding `kontrak` step | `HrisOnboardingService::LANGKAH_BAWAAN[0]` ("Tanda tangan kontrak", tick-box only, no link) | Optional link: step stores the `hris_kontrak.id` when HR ticks it. Non-blocking nice-to-have, NOT in the first build. |
| C8 | Exit flow | `HrisKaryawanService::keluar` (`alasan_keluar KONTRAK_HABIS` exists) | Unchanged; contracts only *suggest* (C6 worklist), HR still clicks. |
| C9 | Import backfill | `HrisImporKaryawanService` (`:123-124` maps `probationEnd/contractEnd` → single-date columns); `OrangImporter` similar | Migration sketch (gated, NOT executed): one `hris_kontrak` row `urutan=1` per karyawan with either date, `jenis` from `status_kerja` (PROBATION→first-contract-with-probation, KONTRAK→PKWT, TETAP→PKWTT, MAGANG→PKWT short), `mulai` from `tanggal_gabung` (nullable where unknown → row flagged `butuh_mulai`). HR corrects flagged rows before C1/C2 switch on. |

Verify result: C1–C4, C8, C9 trace to existing call sites above; C5 (predicate + 3 checkpoints) and C6 (7th kind) are NEW and marked so. → proceed.

## The four mentor questions (grilling-ready, 2026-10-15 format)

### Q1. Where does the contract/probation data live today? (What do we import?)

- **Recommendation:** Talenta export (contract start/end, probation end per
  employee, matched on `talenta_id` — the same identity the Karyawan importer
  uses, E11) as primary; the legacy HR panel DB (`hr.employees`
  `joinDate/contractEnd/probationEnd`, cf. `docs/db/audit-core.md:362`) as
  cross-check; where both are silent, HR enters `mulai` by hand on the
  flagged-rows worklist (C9). One import command reusing the
  `--coba` (dry-run-then-rollback) convention, never against shared dev/prod
  (CLAUDE.md §0 pattern, same as E11).
- **Cost of wrong:** importing from the wrong source (or hand-typing all
  ~crew) either invents anniversaries (wrong CUTI grants — money-adjacent,
  HR has to claw back leave) or burns a week of HR data entry and still
  mistypes dates. Both poison every consumer C1–C6 at once since they share
  one table.
- **What breaks if guessed:** C2 grants 12 days on the wrong anniversary;
  expiry warnings (C6) fire for the wrong people and real expiries stay
  silent — the exact understaffing surprise contracts exist to prevent.

### Q2. Is probation part of contract 1, or its own PROBATION contract?

- **Recommendation:** probation is a *phase inside* `urutan = 1`
  (`akhir_probation` column), NOT a separate `jenis = PROBATION` row. Drop
  PROBATION from the enum (keep PKWT/PKWTT); the proposal's three-way enum
  is the one thing this spike advises against. Rationale: a standalone
  probation row makes "only from the second contract" (L7) uncountable —
  is PKWT-after-PROBATION contract 1 or 2? — and doubles the rows HR must
  keep consistent at every renewal.
- **Cost of wrong:** guessing "separate row" bakes an off-by-one into the
  quota rule: first-PKWT staff either get 12 days a year early (over-grant
  across the whole crew) or wait an extra contract (systematic under-grant,
  crew-visible unfairness). Migrating later means rewriting every
  anniversary already granted.
- **What breaks if guessed:** C1/C5 disagree about who is "in probation"
  (predicate reads a row that may not exist) → CUTI refused for people who
  earned it, or granted in probation against policy.

### Q3. Do the 12 days reset every anniversary inside a long (multi-year PKWTT/PKWT) contract?

- **Recommendation:** yes — reset on each `mulai` anniversary, remainder
  expires (same FIFO+`kedaluwarsa` machinery as PH, L4 pattern). A
  3-year PKWTT = 3 × 12, use-it-or-lose-it yearly. Alternative on the table
  if mentor objects: reset only on new *rows* (renewals), which makes a
  3-year PKWTT worth 12 total — say so explicitly, because that is the
  expensive reading.
- **Cost of wrong:** guessing "no reset" silently cuts long-contract crew
  from 36 to 12 days over 3 years (or guessing "reset" over-grants if the
  policy is really per-contract). Leave balances are crew-visible on day
  one; the wrong guess is discovered as a complaint, not a log line.
- **What breaks if guessed:** C2 sets the wrong `kedaluwarsa`; `hanguskan`
  then destroys earned leave (or hoards it) automatically and irreversibly
  — ledger rows are append-only, so the fix is compensating adjustments per
  person, not a revert.

### Q4. Does PKWTT follow the same 12-day rule?

- **Recommendation:** yes — same 12 days, same anniversary reset, same
  probation phase on `urutan = 1`. One rule for all `jenis`; the only
  PKWTT special-case is `selesai = NULL` (no expiry warning, C6 skips).
  Rationale: L7 states the rule without a `jenis` qualifier, and a second
  rule doubles the test surface of C1/C2 for no known policy reason.
- **Cost of wrong:** a separate PKWTT quota (e.g. "more days for TETAP")
  granted by guess is a payroll-adjacent promise; clawing back leave from
  permanent staff is the worst possible version of this mistake.
- **What breaks if guessed:** C1 returns different quotas per `jenis`
  without policy backing; every payslip-phase-b conversation (P3) then
  inherits the invented split.

## Sequencing (migration gated, no PWA surface yet)

1. **Migration + model + HR read/write endpoints**, shipped inert: table
   behind the existing settings-gate pattern (`kontrakAktif` default false,
   same shape as `kpiInputAktif`, `HrisSettingsService`), PWA shows nothing.
   Follows the E-series precedent (schema first, consumers later).
2. **Backfill import** (`--coba`, local-only) → flagged-rows worklist → HR
   corrects `mulai`/missing rows. C1/C2 stay on settings until flags clear.
3. **Flip consumers in order:** C1 (display) → C2 (grants) → C5 (probation
   gate) → C6 (expiry notices). Each is independently revertible to the
   settings/manual behavior.
4. **PWA surface later (explicit non-goal now):** crew "Kontrak saya" screen
   and HR contract CRUD wait until the ledger behavior survives one full
   pay period. C6 reuses existing screens (`/profil`, `/kelola/karyawan`);
   C7's berkas link is phase 2.

## What each month of delay costs (parallel-pay-period risk)

The hard wall is **Mar 2027** (Talenta off) with a full parallel pay period
in **Jan–Feb 2027** comparing recaps. Contracts gate the correctness of
that comparison (quota grants, probation refusals, expiry staffing):

| Slip to | Cost |
|---|---|
| Dec 2026 | C6 misses the Jan roster cycle — heads plan Jan–Feb without expiry warnings; first understaffing surprise lands in the parallel period itself, contaminating the comparison Talenta is being judged on. |
| Jan 2027 | No contract-driven quota during the parallel run — HR grants CUTI manually under load (exactly the error-prone process HRIS replaces); every manual grant is a reconciling difference vs Talenta. Probation still unenforced through the highest-turnover months. |
| Feb 2027 | Point of no return: one pay period is no longer available for a clean parallel run with contracts live. Cutover becomes Talenta-off without a trusted quota/expiry comparison, or the Mar 2027 date moves. |

Cheapest path stays one grilling session in the 2026-10-15 format — Q1–Q4
above are written to be answered in that room, no code reading required.

## Non-goals (explicit)

No PWA surface (no "Kontrak saya" screen, no HR contract CRUD UI beyond the
flagged-rows correction list); no payroll rates or fixed-salary columns
(P3 stays out); no change to the exit/deactivation rules (E9 stands);
no backfill execution (local-only `--coba` when built).
