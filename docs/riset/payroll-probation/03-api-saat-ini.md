# Payroll & Probation — pemetaan implementasi saat ini (laksamana-api)

Tanggal: 2026-10-30. Read-only; tidak menyentuh DB.

## 1. Modul

- **Payroll = `app/Modules/Hris/`** (greenfield, tabel `core`, B1–B6). Bukan `app/Modules/Hr/` (modul Hr lama: roster/absen lama, tidak ada kata gaji/payroll/upah — grep kosong).
- **Legacy compat: TIDAK ADA untuk payroll.** Hris greenfield, hanya `/api/v1/hris/...` (tidak ada `routes/legacy.php` di Hris; satu-satunya `routes/v1.php`: `app/Modules/Hris/routes/v1.php`). Modul Hr lama punya legacy (`app/Modules/Hr/routes/legacy.php`) tapi tanpa payroll.
- Dokumen kontrak: `docs/api/hris.md:488-504` (tabel Payroll P4), `docs/modules/payroll-hris.md:16-42` (ringkasan endpoint), `docs/db/hris.md` (skema — belum dibaca barisnya, lihat migrasi di bawah).

## 2. Tabel / kolom

- `hris_gaji_struktur` — **satu baris per user** (`user_id` unique): `database/migrations/2026_10_30_100000_create_hris_payroll_tables.php:51-62`. Kolom: `pokok` (rupiah), `tunjangan` JSON `[{nama, nominal, kena_pajak, kena_bpjs}]`, `bank_nama`, `bank_no`, `npwp`, `ptkp`, **`probation` boolean default false** (`:60`). Model: `app/Modules/Hris/Models/HrisGajiStruktur.php:13-24` (casts `pokok integer, tunjangan array, probation boolean`).
  - **Tidak ada kolom `gaji_probation` / `pokok_probation` / gaji kedua.** Hanya satu angka `pokok` + satu flag `probation`.
- `hris_karyawan` — record HR per User: `database/migrations/2026_10_20_090000_create_hris_karyawan_tables.php:87-112`. Kolom relevan: `status_kerja` nullable (`:96`, PROBATION|KONTRAK|TETAP|MAGANG — check constraint `:132`), `tanggal_gabung` (`:103`), **`akhir_percobaan`** date nullable (`:104`), `akhir_kontrak` (`:105`). Model: `app/Modules/Hris/Models/HrisKaryawan.php:20` (`STATUS_KERJA`), casts tanggal `:31-36`.
- `hris_payroll_pengaturan` (`..._payroll_tables.php:44-49`): dokumen settings berversi (`versi` + `isi` JSON). Kunci `dendaProbation` (`{aktif, telatPerKejadian, alpaPerHari}`, default di `app/Modules/Hris/Services/HrisPayrollStrukturService.php:33`).
- `hris_payroll_run` (`:96-105`): `bulan` unique, `status` DRAF|REVIEW|TERKUNCI, `sidik_draf`. `hris_payroll_slip` (`:107-115`): `run_id + user_id` unique, `isi` JSON snapshot beku.

## 3. Endpoint v1 (prefix `/api/v1/hris`, `app/Modules/Hris/routes/v1.php`)

- `GET payroll/pengaturan` / `PUT payroll/pengaturan` (`routes/v1.php:136-137`; controller `app/Modules/Hris/Http/V1/HrisPayrollStrukturController.php:30-65`; service `HrisPayrollStrukturService.php:58-94`). PUT menolak kunci tak dikenal (`:76-78`).
- `GET payroll/struktur?user_id` / `PUT payroll/struktur/{user_id}` / `GET payroll/struktur/saya` (`routes/v1.php:138-140`; controller `:69-112`). Body PUT: `{pokok?, tunjangan?[], bank_nama?, bank_no?, npwp?, ptkp?, probation?}` — validasi `:85-97`; service `HrisPayrollStrukturService.php:277-316` (`probation` disimpan sebagai bool `:298`, pemetaan baca `:364-375`).
- `POST payroll/run/{bulan}/susun` (`routes/v1.php:161`; controller `app/Modules/Hris/Http/V1/HrisPayrollRunController.php:38` validasi `baris.*.prorata_hari` nullable 0–31). Service `app/Modules/Hris/Services/HrisPayrollRunService.php:298-311` membangun `$hadir` per baris; `statusKaryawan` diturunkan dari flag struktur: `:309` `'statusKaryawan' => (bool)($struktur['probation'] ?? false) ? 'probation' : 'tetap'`.
- `POST payroll/run/{bulan}/setuju|kunci|rapel`, `GET payroll/run/{bulan}/bank|export`, `GET slip`, `GET payroll/laporan` (`routes/v1.php:162-166,155-156`; kontrak `docs/api/hris.md:498-504`).
- Karyawan (status/tanggal): `POST/PATCH kelola/karyawan[/{userId}]` (`routes/v1.php:207-212`); service `app/Modules/Hris/Services/HrisKaryawanService.php:505-510` validasi `status_kerja`, `:478` parse `tanggal_gabung/akhir_percobaan/akhir_kontrak`, baca `:618-619`.

## 4. Rule prorata & probation di engine

- Prorata kerja (E2), `app/Modules/Hris/Services/HrisPayrollHitung.php:236-247`: `hariDibayar = min(max(0, prorataHari ?? hadir), hariKerja)`; `faktorProrata = hariDibayar / hariKerja`; `pokok = pokokPenuh × faktorProrata` (`:243`); semua tunjangan diskala sama (`:244-247`). `prorata_hari` = override manual per baris run (untuk joiner mid-month), default = `hadir` (`:239`).
- Efek probation di gaji: **hanya denda kehadiran**, `HrisPayrollHitung.php:310-322`. Jika `statusKaryawan == 'probation'` dan `dendaProbation.aktif`: `dendaTelat = telatKali × tarif`, `dendaAlpa = alpaHari × tarif` (`:317-322`); keduanya dikurangkan dari THP (`:324-326`). **Besaran pokok/tunjangan tidak berubah karena probation.**
- Tidak ada logika tanggal otomatis: engine tidak membaca `akhir_percobaan`/`tanggal_gabung`; `statusKaryawan` hanya dari flag boolean struktur (`HrisPayrollRunService.php:309`). Tidak ada split dua tarif dalam satu bulan.

## 5. Jawaban eksplisit

- (a) **TIDAK BISA setting gaji probation ≠ gaji tetap per karyawan.** Skema hanya punya satu `pokok` (+ satu set tunjangan) per `user_id` (`..._payroll_tables.php:51-62`); `probation` hanyalah boolean (`:60`, `HrisGajiStruktur.php:22`, `HrisPayrollStrukturService.php:298`). Tidak ada kolom gaji kedua.
- (b) **TIDAK ADA prorata otomatis di bulan transisi probation→tetap.** Satu-satunya prorata adalah faktor manual `prorata_hari/hari_kerja` yang diskala linear ke SEMUA komponen (`HrisPayrollHitung.php:239-247`, rumus `pokok = pokokPenuh × hariDibayar/hariKerja`). Tidak ada pembobotan dua tarif (mis. `n1×gaji_prob + n2×gaji_tetap ÷ hariKerja`) di codebase (grep `prorata` hanya di `HrisPayrollHitung.php:24,239-243,347`, `HrisPayrollRunService.php:308,348,406`, `HrisPayrollRunController.php:38`, `docs/api/hris.md:497`).
- (c) Yang hilang vs ekspektasi user: (1) kolom/setting gaji probation per karyawan (atau struktur ganda efektif-tanggal); (2) kolom gaji post-probation terpisah; (3) rule transisi otomatis berbasis `hris_karyawan.akhir_percobaan` (split-bulan dua tarif) — saat ini transisi hanya bisa diwakili manual: HR mengedit `pokok` + membersihkan flag `probation` sebelum run, atau mengoreksi lewat `rapel` bulan berikut (`POST payroll/run/{bulan}/rapel`, `docs/api/hris.md:500`), atau mengutak-atik `prorata_hari` manual yang tetap memakai satu tarif.

## 6. docs/migrasi & issues

- `laksamana-api` tidak punya `docs/migrasi/` (itu repo office-vue). Di repo ini: `docs/modules/payroll-hris.md:83-97` ("Sisa manual": impor CSV Talenta manual, auto-pull absensi follow-up, role payroll sempit, kasbon/bonus tunda) — tidak menyebut probation-ganda/prorata-transisi.
- `docs/erp/sdm.md`: grep `probation|prorata|gaji` → kosong (belum mengatur payroll).
- GitHub issues (`gh issue list`): pencarian `payroll/probation/prorata` tidak mengembalikan hasil; daftar all-state 30 teratas hanya menyentuh HRIS di #344 (profil), #346 (roster/ubah-shift), #347 (aturan sakit), #334 (impor HR lama), #350 (SPLIT) — tidak ada issue payroll/probation terbuka.
