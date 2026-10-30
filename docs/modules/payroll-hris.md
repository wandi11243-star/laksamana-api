# payroll-hris — frontend integration note

Payroll backend (Tasks 0–7, branch `feat/payroll-backend`) is done and green.
This note is the handoff to the PWA repo `laksamana-hris`: which endpoints to
call, how the planned `lib/payroll-api.ts` adapter maps onto them, how to
regen types, and what is still manual. Full contract: `docs/api/hris.md`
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
| 6 | `POST lembur` | kru | `{tanggal, mulai, selesai, alasan, pra_setuju: true, dispensasi?, idempotency_key?}` → `201` (replay `200`) |
| 7 | `POST lembur/{id}/kepala` | Kepala Divisi | `{status: DISETUJUI\|DITOLAK, nota?}`; reject needs `nota` |
| 8 | `POST lembur/{id}/hr` | HR | Settles; deciding again is `409 already_decided` |
| 9 | `POST klaim` | kru | `{tanggal, kategori: BBM\|parkir\|ATK\|medis\|dinas, nominal, struk_nama, idempotency_key?}`; `struk_nama` is the receipt FILE NAME (no upload), mandatory; monthly `plafonKlaim` counts pending rows |
| 10 | `POST klaim/{id}/kepala` | Kepala Divisi | Same shape as lembur (7) |
| 11 | `POST klaim/{id}/hr` | HR | Re-checks the plafon at settlement; reject pays nothing so it never blocks |
| 12 | `POST payroll/run/{bulan}/susun` | HR | `{hari_raya?, baris?[{user_id, hadir?, hari_kerja?, prorata_hari?, telat_kali?, alpa_hari?, masa_kerja_bulan?, thr_manual?}]}`; locked month `409 run_terkunci` |
| 13 | `POST payroll/run/{bulan}/setuju` | HR | Approves the draft, binds `sidik_draf`; missing draft `404` |
| 14 | `POST payroll/run/{bulan}/kunci` | owner | Freezes the month into immutable snapshots; refused without approval (`422 belum_disetujui`) or with a non-empty queue (`422 antrean_belum_kosong`); twice is `409 sudah_terkunci` |
| 15 | `POST payroll/run/{bulan}/rapel` | HR | `{user_id, selisih, alasan?}`; signed correction paid in the next run; locked target `409 run_terkunci` |
| 16 | `GET payroll/run/{bulan}/bank` | HR | Transfer file, CSV **bytes** (`bank-{bulan}.csv`), frozen snapshot only |
| 17 | `GET payroll/run/{bulan}/export` | HR | Workbook, XLSX **bytes** (`payroll-{bulan}.xlsx`), frozen snapshot only |
| 18 | `GET slip?bulan=&user_id?` | scoped | Own frozen payslip, or `data: null` when the month has no locked row; another user `403` |
| 19 | `GET payroll/laporan?bulan=&divisi?` | HR | Month report over the frozen snapshot (`baris[]`, `jumlah_orang`, employer-cost `total`); exact division filter |

Gate berkas: HR menyiapkan bank/export dari snapshot; yang membekukan angka adalah pemilik via `kunci`.

Not built (intentional `404 SegeraHadir`): `POST kasbon`, `POST bonus`.

## Adapter: store lokal → endpoint baru

The PWA plan (`docs/superpowers/plans/2026-10-30-payroll.md`, Task 2) builds
`apps/web/src/lib/payroll-api.ts` (`get/post/del`) against `localStorage`
first. When wiring it to this backend, map each store call to the row above
without changing the UI:

- `getPengaturan` / `simpanPengaturan` (`hris_payroll_pengaturan_v1`) → rows 1–2.
- `simpanStruktur` / `ambilStruktur` (`hris_payroll_v1`) → rows 3–5
  (`/saya` for crew ESS).
- `buatRun` / `kunciRun` / `tambahRapel` → rows 12–15 (`susun` → `setuju` →
  `kunci`; `rapel` targets the month it is paid in).
- `hitungGaji` preview (`lib/payroll/hitung.ts`) stays client-side for the
  instant preview only — the draft from row 12 is the truth (net-up gross-up,
  TER/BPJS tables and rounding all resolve server-side).
- Lembur/klaim submits keep the same `idempotency_key` semantics (row header).
- `slip` ESS reads row 18: frozen snapshot only, never a live preview —
  render the empty state when `data` is `null`, not the preview math.
- Rows 16–17 return file bytes, not JSON: download, don't `response.json()`.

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
- **Auto-pull absensi**: run drafts take manual `baris[]`
  (`hadir/hari_kerja/telat_kali/alpa_hari`); pulling them from punches/rekap
  automatically is a follow-up.
- **Role payroll sempit**: the gate today is module-HR (`assertHr`, owner for
  `kunci`); the dedicated payroll role (payroll khusus + pemilik, kru only
  own slip) from the frontend plan is not implemented.
- **Kasbon/bonus tunda**: still `404 SegeraHadir` by ruling (Task 4); no
  schema, no UI.
