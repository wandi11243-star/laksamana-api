# payroll-hris — frontend integration note

Payroll backend is the only payroll data source: the PWA has no local mode.
This note is the handoff to the PWA repo `laksamana-hris`: which endpoints to
call, how to regen types, and what is still manual. Full contract: `docs/api/hris.md`
(Payroll P4 sections) + `docs/api/openapi.json` (hand-maintained — there is
no backend generator; edit it by hand and keep `HrisOpenApiTest` green).

Base path is `/api/v1/hris` below. Auth everywhere: `Authorization: Bearer
<token>` (Sanctum; PWA keeps it in `localStorage hris_token`). Errors use the
v1 envelope `{error: {code, message, details}}`. Overtime/claim submits accept
`idempotency_key` (max 64 chars): same key + same payload replays `200`, any
other payload on the same key is `409 idempotency_bentrok`.

## Endpoint ringkas

| # | Method + path | Who | Body / query |
|---|---|---|---|
| 1 | `GET payroll/pengaturan` | HR | Versioned engine settings (`versi` + knobs) |
| 2 | `PUT payroll/pengaturan` | HR | Any subset of keys; unknown keys `422`; writes a new `versi` |
| 3 | `GET payroll/struktur?user_id=` | HR | One salary structure (zeroed defaults when never set) |
| 4 | `GET payroll/struktur/saya` | kru | Own structure (ESS read-only) |
| 5 | `PUT payroll/struktur/{user_id}` | HR | `{pokok?, tunjangan?[{nama, nominal, kena_pajak?, kena_bpjs?}], bank_nama?, bank_no?, npwp?, ptkp?, probation?}` (max 20 rows) |
| 6a | `GET lembur?bulan=`, `GET klaim?bulan=` | HR, Kepala Divisi | One run month; HR all, a Kepala Divisi the divisions they head |
| 6b | `GET lembur/saya`, `GET klaim/saya` | kru | Own filings, newest first, max 200; `?bulan=` optional |
| 6c | `GET payroll/pengaturan/kru` | kru | Figures for crew forms, no tax tables or fines |
| 6d | `GET payroll/run/{bulan}` | HR, Finance | Read-only run: snapshot when locked, live computation otherwise, `status: BELUM` without a run, `draf_berubah`, stored `masukan` |
| 6 | `POST lembur` | kru | `{tanggal, mulai, selesai, alasan, pra_setuju: true, dispensasi?, idempotency_key?}` → `201` (replay `200`) |
| 7 | `POST lembur/{id}/kepala` | Kepala Divisi | `{status: DISETUJUI\|DITOLAK, nota?}`; reject needs `nota` |
| 8 | `POST lembur/{id}/hr` | HR | Settles; deciding again is `409 already_decided` |
| 9 | `POST klaim` | kru | `{tanggal, kategori: BBM\|parkir\|ATK\|medis\|dinas, nominal, struk_nama, idempotency_key?}`; `struk_nama` is the receipt FILE NAME (no upload), mandatory; monthly `plafonKlaim` counts pending rows |
| 10 | `POST klaim/{id}/kepala` | Kepala Divisi | Same shape as lembur (7) |
| 11 | `POST klaim/{id}/hr` | HR | Re-checks the plafon at settlement; reject pays nothing so it never blocks |
| 12 | `POST payroll/run/{bulan}/susun` | HR | `{hari_raya?, baris?[{user_id, hadir?, hari_kerja?, prorata_hari?, telat_kali?, alpa_hari?, masa_kerja_bulan?, thr_manual?}]}`; locked month `409 run_terkunci` |
| 13 | `POST payroll/run/{bulan}/setuju` | HR, Finance, owner | `{peran: hr\|finance\|owner, sidik}`; one call = one peran, bound to `sidik_draf` (`409 sidik_berubah` when stale). Any order; the drafter may approve as `hr` only (`403 penyusun_tidak_boleh_setuju` otherwise); empty Finance list `422 finance_belum_ditunjuk`; same peran twice is a no-op. The **third approval locks** in the same transaction (immutable snapshots, leave compensation, attendance period); a failing lock precondition (`422 antrean_belum_kosong`, `prasyarat_kunci`, `sidik_berubah`, `saldo_kurang`) rolls the approval back |
| 13b | `POST payroll/run/{bulan}/kembalikan` | Finance, owner | `{catatan, peran?}` required note; back to `DRAF`, **all** approvals cleared, note stored in `catatan_finance`; locked `409 run_terkunci` |
| 14 | ~~`POST payroll/run/{bulan}/kunci`~~ | — | Removed: the third approval locks |
| 15 | `POST payroll/run/{bulan}/rapel` | HR | `{user_id, selisih, alasan?}`; signed correction paid in the next run; locked target `409 run_terkunci` |
| 16 | `GET payroll/run/{bulan}/bank` | HR, Finance | Transfer file, CSV **bytes** (`bank-{bulan}.csv`), frozen snapshot only |
| 17 | `GET payroll/run/{bulan}/export` | HR, Finance | Workbook, XLSX **bytes** (`payroll-{bulan}.xlsx`), frozen snapshot only |
| 18 | `GET slip?bulan=&user_id?` | scoped | Own frozen payslip, or `data: null` when the month has no locked row; HR and Finance may open another user's row |
| 19 | `GET payroll/laporan?bulan=&divisi?` | HR, Finance | Month report over the frozen snapshot (`baris[]`, `jumlah_orang`, employer-cost `total`); exact division filter |

Gate berkas: HR menyiapkan bank/export dari snapshot; angka membeku ketika tiga persetujuan (HR, Finance, pemilik) lengkap — yang ketiga mengunci. Status: `DRAF` (tanpa persetujuan), `REVIEW` (minimal satu), `TERKUNCI`. Kolom: `setuju_hr_oleh/at`, `setuju_owner_oleh/at`, `setuju_finance_at` (migrasi `2026_11_14_110000`); `setuju_finance`/`disetujui_finance_oleh` tetap dipakai.

Not built (intentional `404 SegeraHadir`): `POST kasbon`, `POST bonus`.

## Rules for clients

- Attendance comes from the monthly recap. A `baris` row carries only what HR overrides (`hadir`, `hari_kerja`, `prorata_hari`, `telat_kali`, `alpa_hari`); each draft line reports `sumber_hadir` (`absensi`, `manual`, `bawaan`) and `rincian_hadir`.
- `bawaan` means no scheduled day in the month: the line falls back to the standard month (`hariKerjaSebulan`) scaled by the days employed, so HR must review it. A partial month with a roster uses the person's own pattern instead: `hari_kerja` is their scheduled days stretched over the whole month (scheduled days ÷ employed fraction), so working every scheduled day pays exactly that fraction. `keluar` means not employed this month: only overtime, claims and rapel are paid.
- The draft's `peringatan.tanpa_struktur` lists employed people left out of the run. `prasyarat` lists what blocks the lock as `{kode, jumlah, pesan}`; the locking (third) approval answers `422 prasyarat_kunci` while it is not empty. A successful lock also locks the attendance period.
- Bonus and other deductions are per month and per person: `tambahan` and `potongan_lain` on a run line. Bonuses count as taxable income when tax is on. A negative THP blocks the lock (`thp_minus`).
- A salary change starts at the first of a month (`hris_gaji_perubahan`), or on `berlaku_tanggal` inside it. A run reads the newest change whose month has come. With `pergantianGaji = prorata` a date after the 1st splits that month by day (docs/api/hris.md, "Salary change inside a month"); with `bulan_berikutnya` the package starts next month. `PUT struktur` corrects the change in force, not the base row. A locked run in that month or later refuses the change: fix paid months with rapel.
- The draft's `peringatan.pergantian_gaji` lists lines whose package changes this month but could not be split (HR typed `prorata_hari`, `hari_kerja` or a moving `hadir`, or no per-date recap); they pay the old package for the whole month. Show `baris[].pergantian_gaji_tertahan.pesan` next to the line, and a note `Gaji berubah mulai {tanggal}` for `baris[].pergantian_gaji` and on the slip.
- A leaver's unused leave is a suggestion (`keluar_bulan_ini`: `sisa_cuti`, `upah_harian`, `usulan_kompensasi`), with `upah_harian` = (pokok + fixed allowances except meal) / `hariKerjaSebulan`. HR adds it as a `tambahan` line carrying `kompensasi_cuti_hari`; the lock takes those days off the CUTI ledger (`KOMPENSASI_PAYROLL`) and refuses if the balance is too small.
- Finance reads the settings behind a draft (`GET payroll/pengaturan`) but cannot change them.
- Tax and BPJS are off by default (`pajakAktif`, `bpjsAktif` in settings; owner, 5 November 2026: neither is used in Talenta). While off, `pph_ter`, `tunjangan_pajak`, `bpjs_karyawan` and `bpjs_perusahaan` are 0 and the tables are ignored. Locked slips keep their frozen figures.
- The meal allowance on a slip (`uang_makan`, `hari_makan`) comes from the recap, not from the structure's Makan row, whose nominal is ignored; its tax/BPJS flags still apply. It is also left out of the THR base.
- Opening a screen reads with row 6d; `susun` runs only on an explicit HR action. A key left out of the `susun` body keeps its stored value.
- `plafonKlaim` accepts one figure or a map per kategori (`BBM`, `parkir`, `ATK`, `medis`, `dinas`); a kategori missing from the map has plafon 0.
- Slip reads row 18: render the empty state when `data` is `null`.
- Rows 16–17 return file bytes, not JSON: download, don't `response.json()`.
- The approval fingerprint now covers probation fines, so changing only `alpa_hari` or `telat_kali` voids the approval.

Audit-safety (already server-side, don't re-implement): slip/laporan audits
carry ids only, struktur audits carry field names only — nominals never enter
`hris_audit`. Tests use dummy crew Rp 3jt, never real salaries.

## gen:api regen (manual)

Backend `openapi.json` is edited by hand. After any contract change here,
regen the PWA types in repo `laksamana-hris`:

```bash
cd laksamana-hris/packages/api
OPENAPI_SRC=/path/to/laksamana-api/docs/api/openapi.json pnpm gen:api
pnpm gen:api:check   # 0 = match, 1 = drift, 2 = no input
```

`OPENAPI_SRC` must be set explicitly when the backend checkout is not the
sibling `laksamana-api` directory (e.g. this worktree). `gen:api:check` is
the CI gate on the frontend side.

## Sisa manual

- **Browser**: wire the PWA screens (struktur form + live preview, run
  kelola, ESS slip) and check 390px + 1366px, terang/gelap, against a local
  API (`php artisan serve`, restored dump) — never dev/prod data for writes.
- **CSV Talenta nyata**: real-export import (karyawan + struktur seed) is
  still manual; tests only cover `impor('test')` fixtures.
- **Role payroll sempit**: the gate today is module-HR (`assertHr`; the owner gives the
  `owner` approval); the dedicated payroll role (payroll khusus + pemilik, kru only
  own slip) from the frontend plan is not implemented.
- **Kasbon/bonus tunda**: still `404 SegeraHadir` by ruling (Task 4); no
  schema, no UI.
