# Spike 029 report: OFF and TUKAR request types (design)

Date: 2026-10-28. No production code changed. Phase-1 boundary confirmed, no drift.

## 0. Drift check (pass — no STOP)

- `laksamana-api/docs/modules/hris.md:21`: "all requests (CUTI, PH, IZIN; later OFF, TUKAR)". Still says later.
- `hris.md:78` (L1): "Phase 1 covers CUTI, PH and IZIN … OFF and TUKAR follow." Unchanged.
- `app/Modules/Hris/Services/HrisRequestService.php:30`: `JENIS = ['CUTI','PH','IZIN']`; `assertJenis` (:99-107) still rejects anything else with "Jenis pengajuan harus CUTI, PH, atau IZIN."
- `app/Modules/Hris/Http/V1/HrisRequestController.php` store (~:50-57): `jenis` validated as free string, passed to `create()` → `assertJenis`. Phase-1 set only.
- OFF/TUKAR not partially modeled as request types: no `OFF`/`TUKAR` jenis anywhere in `HrisRequestService`, no `shift_tujuan`/partner column on `hris_pengajuan`. (One related flow exists — `HrisUbahShiftService`, see §3 — but it is a separate table/flow, not a request jenis. Not a STOP; evidence below.)

## 1. Legacy spec pass (read-only, `laksamana-office` never edited)

### 1a. Request plumbing — `jadwal-mysql/lib_jadwal_mysql.php`

- `simpan_pengajuan()` (:590-650): any crew files `{userId, dari, sampai, jenis, alasan, shift, jamMulai, jamSelesai}`; `status` forced `MENUNGGU` server-side (decider never uses this endpoint). Default `jenis` is `'OFF'`. `shift` (VARCHAR(16)) holds the requested shift for TUKAR/UBAH; explicitly NOT validated against the shift list (definitions live in a JSON blob in `jadwal_setting`; the head's approval is the validation).
- `putus_pengajuan()` (:652-725): two-step enforced server-side — `MENUNGGU --head--> MENUNGGU_HRD --HRD--> DISETUJUI`, either side may `DITOLAK`. Head step belongs to the crew's division head (or anyone if the division has no head yet); the HRD step refuses unless previous state is `MENUNGGU_HRD`. Head identity kept in separate `head_at/head_oleh` columns so the HRD decision does not overwrite it. Decided rows may be reopened to `MENUNGGU` (undo path).
- Schema (:121-156): `jadwal_pengajuan(id, user_id, jenis DEFAULT 'OFF', tgl_mulai, tgl_selesai, alasan, status, dibuat_*, putus_*, putus_nota, shift, jam_mulai, jam_selesai, head_at, head_oleh)`. Single `user_id` — **no second/partner user column anywhere**.

### 1b. Form + approval UX — `deploy/jadwal/index.html`

- `JENIS_AJU` (:816-829): `OFF:'Ganti Hari Off'`, `IZIN`, `CUTI`, `TUKAR:'Tukar Shift'`, plus `UBAH` kept only as a label for old rows (removed from the form 19 Aug 2026). `JENIS_AJU_PILIH = ['OFF','IZIN','CUTI','TUKAR']` (:834).
- One date only: `kirimAju` sets `sampai = dari` (:~4954). Old rows may still carry ranges; new filings are single-day.
- `AJU_KE_SHIFT = {OFF:'OFF', IZIN:'IZIN', CUTI:'CUTI'}` (:855): for these three the target cell is fixed by jenis — no picker (offering one invites nonsense like "Izin but shift SIANG").
- TUKAR: crew picks the target shift from buttons (`gambarShiftAju`, :~4906-4935), filtered to **non-libur shifts only** (`!shiftDef(k).libur`). The modal also shows the current cell (`gambarShiftSekarang`, :~4880) so filer and head both see what will be overwritten — added explicitly because "approved request with unchanged roster" was the costliest failure in the module.
- Approval (`putuskan`/`kirimPutusan`, :~5020-5115): confirmation dialog names days + target shift + overwritten state. On `DISETUJUI` with a known `tShift`, the client writes the cell(s) itself (`tulisSel`); TUKAR rows filed before the `shift` column existed have no target and are approved **without touching the cell** (head fills it manually — guessing was judged more dangerous).

### 1c. OFF semantics (legacy)

"Ganti Hari Off" = crew asks for that date to become their day off. Approved → cell `OFF` (a `libur:1` shift, red `#FF0000`, `SHIFT_BAWAAN` :805-815). No quota, no balance, no ledger of any kind in legacy — OFF is purely a roster mark. Multi-day OFF in old rows possible; new form single-day.

### 1d. TUKAR semantics (legacy) — CORRECTS the spike premise

**Legacy TUKAR is a single-person, single-date, single-cell shift change, NOT a two-person/two-cell swap.** Evidence: one `user_id` per row, one date (`sampai=dari`), one `shift` target column, one cell written on approval, no partner/consent fields or UI anywhere in `lib_jadwal_mysql.php`, `api.php`, or `deploy/jadwal/index.html` (full-text `tukar` search returns only these flows plus prose). There is no "swap with crew B" flow to be compatible with. If the owner wants true two-party swaps, that is a **new feature**, not a port (§5 non-goals).

## 2. OFF cell semantics draft (HRIS)

OFF needs almost no new machinery — every consumer already handles an OFF cell:

| Consumer | Current handling (no change needed) |
|---|---|
| Roster cell model | `HrisShiftService::TERKUNCI = ['OFF','IZIN','CUTI','LAIN']` — OFF is a locked shift definition, same as legacy `libur:1` |
| Punch/queue | OFF cell → `HARI_LIBUR` queue reason (`HrisAttendanceService.php:301`, header comment :32); punching on OFF stays filable, never `TANPA_SHIFT` |
| Monthly rekap | OFF → `LIBUR` (`HrisRekapAbsensiService.php:119`) |
| Meal allowance (P2) | "Sick, IZIN, CUTI, OFF and ALFA do not count" (`hris.md:160-166`) |
| Contract | v1 Jadwal contract untouched (PH→OFF precedent already writes OFF cells, `HrisRequestService.php:378`) |

Draft: add `OFF` to `JENIS`; **no ledger movement** (skip `saldo->gunakan` like `IZIN` — extend the existing `jenis !== 'IZIN'` guards to `! in_array(jenis, ['IZIN','OFF'])` in `approve()` ~:341 and `refund()` ~:369); cell = `OFF` with note `'Off'` (parallel to `'Cuti'`/`'Izin'` in `cellNote()`, ~:390-400); cancel = refund-less cell delete (pattern already exists). Period lock (`pastikanTerbuka`) and locked-month refusal apply unchanged. Multi-day: allow ranges like CUTI (legacy old rows had them); single-day remains the common case.

## 3. TUKAR transaction sketch — single cell, and half of it is already built

Since TUKAR = one person, one date, one target working shift, the "two-cell swap / lock order / partial-state" problem in the spike brief **does not exist**. The correct sketch is a single-cell write, and HRIS already has a hardened implementation of exactly that:

- `HrisUbahShiftService` (J10, `hris.md:155`): one crew, one `tanggal_kerja`, target must be an active working shift (`assertBisaDiajukan`, :~130-190 — mirrors the legacy non-libur filter, plus division-shift and started-shift/punch guards legacy never had). Intent committed before the Jadwal side effect; durable `APPLYING` state; source-cell fingerprint CAS under row lock; operation marker on the legacy row; idempotency key (fixes the legacy double-click-double-filing bug the old client worked around with button locking); every change lands a roster event.
- The one deliberate difference: ubah-shift approval is **head-direct, no HRD step** (J10), while legacy TUKAR went through the two-step head→HRD chain like every other request.

`rekonsiliasiJadwal` (`HrisHarianService.php:124-156`) check: it scans approved `hris_pengajuan` rows and reports dates whose cell is **fully absent** (`jadwal_sel_hilang` audit). It checks presence, never content (heads may legitimately re-edit a written cell). Verdict: an OFF-as-request flow is covered as-is; a TUKAR-as-request flow would be covered for presence but a head-edited target shift is indistinguishable from a correct one — same limitation as all current jenis, accepted, not new. If TUKAR rides ubah-shift instead, it needs no reconciliation row at all (single write, intent-first, fingerprint CAS).

## 4. Approval-chain recommendation

- **OFF: same Kepala Divisi → HRD two-step. Reason:** it is an absence like CUTI/IZIN (coverage must be arranged, meal day removed, rekap shows LIBUR). Keeping one chain for all absences avoids a "which flow is this" training burden during the Jan–Feb 2027 parallel window. Cost-of-wrong if single-step: heads grant off-days HR never sees, breaking the parallel-period recap comparison.
- **TUKAR: head-direct single step — i.e. use the existing ubah-shift flow, do NOT add a TUKAR request jenis. Reason:** a shift change is roster-neutral (the person still works; coverage preserved), which is why J10 already dropped the HRD step for it; legacy's second step added no safety, only latency. Duplicating ubah-shift's fingerprint/idempotency/APPLYING machinery inside `HrisRequestService` buys a second code path for identical semantics. Cost-of-wrong if two-step: every shift swap waits on HRD during the busiest roster months, pushing crew back to WhatsApp arrangements outside the system — the exact failure the legacy comment block calls the costliest. HRD keeps full visibility via roster events + Kelola → Roster → Aktivitas (J12).

## 5. Balance interplay

OFF consumes nothing: no `OFF` ledger type exists (`HrisBalanceService` handles CUTI/PH only), and none should be added — OFF is not an entitlement, it is the absence of a workday. IZIN is the exact precedent (no deduction, no refund). Meal allowance and rekap already exclude OFF cells. No expiry, no payout, no carry interaction.

## 6. Explicit non-goals

1. True two-person swaps (A↔B cells with mutual consent) — new feature, no legacy precedent; needs its own owner spec (consent model, what happens when B's head refuses).
2. Multi-day TUKAR ranges — legacy form is single-date; ubah-shift is single-date.
3. `UBAH` (custom start/end times) revival — deliberately removed legacy-side 19 Aug 2026.
4. OFF quotas/balances or changes to the CUTI/PH ledger.
5. Any frontend (PWA/office-vue) work; any migration of legacy rows.
6. Retroactive TUKAR for past dates or dates with existing punches (ubah-shift already refuses; keep refusing).

## 7. Owner questions (each: recommendation + cost of being wrong)

1. **TUKAR = head-direct via ubah-shift, dropping legacy's HRD second step? → Recommended YES.** Wrong way (keep two-step): swap latency in peak season → off-system WhatsApp swaps, invisible roster. Mitigation kept: HRD sees everything in roster activity.
2. **OFF approval = same two-step as CUTI/IZIN? → Recommended YES.** Wrong way (single-step): HR-blind off-days corrupt the Talenta parallel comparison (Jan–Feb 2027).
3. **OFF note text and multi-day ranges? → Recommend note `'Off'`, allow ranges.** Trivial either way; ranges match legacy old-row capability.
4. **Do you need true A↔B person swaps at all? → Recommend NO for phase 2** unless a concrete case is named; each swap is expressible as two head-approved shift changes today.

## 8. Build sketch (for the implementing issue, not this spike)

OFF: extend `JENIS`, `assertJenis` message, `approve()`/`refund()` IZIN-guards, `cellRows()`/`cellNote()`; tests mirror CUTI create→approve→rekap-LIBUR→cancel. TUKAR: no request-type work; if the owner confirms Q1, only verify the legacy Jadwal panel's TUKAR entry points at ubah-shift semantics during cutover (J9/J14) and close. Contract-⏳ risk (spike maintenance note): none — neither flow touches the leave ledger, so contract answers cannot force rework here.

*Deviation note: `plans/README.md` status row not updated — executor instructions for this session scope the write to the report file only (untracked, no commits).*
