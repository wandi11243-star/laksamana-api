# Payroll Backend (laksamana-api) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Backend payroll di modul Hris (`laksamana-api`, Laravel 12, DB `core`) yang menegakkan aturan kuesioner HR 29 Okt 2026 — cermin server-side dari engine frontend HRIS (branch `feat/payroll-hris`): struktur rinci net-up, lembur flat Rp10.000 maks-4 approve 2-tahap, klaim struk-wajib + plafon, run draft→review→kunci + THR + rapel + bank, slip ESS + gate.

**Architecture:** Tiru pola `meal/*`: controller tipis (validasi shape) → service (semua semantik + `HrisError` Indonesia) → model `CoreRecord` (ULID, `version` optimistik) → tabel `core`. Engine hitung = service murni (port `apps/web/src/lib/payroll/hitung.ts` + TER/BPJS) + Pest unit. Lock transaksional + `lockForUpdate`, snapshot tak pernah update, audit append-only, idempotency `HrisRequestService`.

**Tech Stack:** Laravel 12, PHP 8.4, Sanctum, Pest, MySQL/MariaDB (`core`), OpenAPI (`docs/api/openapi.json` + `tools/openapi-check.php`).

**Spec:** Jawaban kuesioner A1-F3 (pesan user 30 Okt 2026) + `payroll-build-brief.html` §5-§8 + implementasi frontend referensi di worktree `laksamana-hris/.worktrees/feat-payroll-hris` (`lib/payroll/hitung.ts`, `payroll-store/*`, aturan lembur/klaim). Dummy kru Rp 3.000.000 — tanpa gaji asli di tes/fixture.

## Global Constraints

- Koneksi `core`; tests: `php artisan test tests/Feature/Hris/<Area>Test.php` + `tests/Unit/HrisOpenApiTest.php` bila ubah openapi. Kriteria lolos: CI hijau + folder modul tersentuh hijau. Jangan full suite.
- Envelope `ApiResponse::ok/error` (`{data,meta?}` / `{error:{code,message,details?}}`); pesan error Indonesia (`HrisError`).
- Gate route: `auth:sanctum` + `module:hris`; aksi tulis/lock/kunci via `HrisLingkup::assertHr` (admin). Gate payroll sempit = TODO backend (catat di docs, jangan klaim ada).
- Controller hanya validasi shape (`$r->validate`, `date_format:Y-m`, `max` ikut kolom); semua semantik di service.
- ULID PK (`CoreRecord`), kolom `version` auto-naik (klien kirim `berubah`, bentrok → 409); uang `DECIMAL(15,0)`; `bulan` `YYYY-MM`; waktu WIB ms; idempotency_key `max:64` pola `HrisRequestService`.
- Lock: tabel `hris_periode`, guard `HrisPeriodeKunci::pastikanTerbuka`; lock tolak antrean `MENUNGGU > 0` / bulan berjalan / sudah `TERKUNCI` (kode: `409 sudah_terkunci`, `422 antrean_belum_kosong`, `409 periode_terkunci`, `409 terkunci`).
- Audit: `HrisAuditService::record(by,aksi,ref_tipe,ref_id,data)` tiap tulis/lock/buka-slip; tanpa nominal THP di data audit.
- Komentar kode Inggris; string error/label Indonesia. Tes dilarang pakai gaji asli (fixture dummy Rp 3jt).
- Lokal Linux: `.env` dari `.env.example`, `DUMP_DIR=../db-backup-anon tools/restore-dumps.sh`, `php artisan migrate` (core), `php artisan core:import account`, `php artisan serve` (:8000).
- Setiap endpoint baru: route `routes/v1.php` + openapi path + `docs/api/hris.md` + Pest. Frontend `gen:api` regen = langkah manual pasca-merge (catat, jangan kerjakan di repo ini).

## Review Focus

- Net-up gross-up 3-pass vs single-pass: PPh understated bila salah — engine harus iterasi bruto+allowance sampai konvergen (port frontend).
- Prorata tunggal: hadir sudah exclude alpa/sakit; jangan potong ganda (skala + potonganAlpa).
- Kunci dari preview bukan snapshot = integritas dana bocor — ekspor bank/xlsx final wajib baca snapshot.
- Approval Finance terikat sidik draf — perubahan input gugurkan setuju + audit; kunci tolak tanpa setuju berlaku.
- Slip orang lain 403 + tanpa fallback tebak-nama (exact key, null bila tak ada) — privasi gaji.

---

### Task 0: Migrasi + model payroll

**Files:**
- Create: `app/Modules/Hris/database/migrations/2026_10_30_100000_create_hris_payroll_tables.php`
- Create: `app/Modules/Hris/Models/HrisPayrollPengaturan.php`
- Create: `app/Modules/Hris/Models/HrisGajiStruktur.php`
- Create: `app/Modules/Hris/Models/HrisLembur.php`
- Create: `app/Modules/Hris/Models/HrisKlaim.php`
- Create: `app/Modules/Hris/Models/HrisPayrollRun.php` (+ `HrisPayrollSlip` snapshot)
- Create: `app/Modules/Hris/Models/HrisPajakTer.php` + `HrisBpjsTarif.php` (versi per tahun)
- Test: `tests/Feature/Hris/PayrollSchemaTest.php`

**Interfaces:**
- Consumes: `CoreRecord` (ULID, version), koneksi `core`, guard `HrisPeriodeKunci` (reuse).
- Produces: tabel `hris_payroll_pengaturan (versi, isi JSON versioned)`, `hris_gaji_struktur (user_id UNIQUE, pokok, tunjangan JSON + flag pajak/bpjs per komponen, bank, npwp, ptkp, probation)`, `hris_lembur (user_id, tanggal, mulai, selesai, jam, alasan, pra_setuju, tahap kepala/HR, status, idempotency_key UNIQUE)`, `hris_klaim (user_id, kategori, nominal, struk_nama, tanggal, status, idempotency_key UNIQUE)`, `hris_payroll_run (bulan UNIQUE, status draft/review/terkunci, sidik_draf, setuju_finance, kunci_oleh)`, `hris_payroll_slip (run_id, user_id, isi JSON beku, UNIQUE run+user)`, `hris_pajak_ter (tahun, baris JSON)`, `hris_bpjs_tarif (tahun, baris JSON)`. Audit reuse `HrisAuditService`.

- [ ] **Step 1: Write the failing test**

```php
// tests/Feature/Hris/PayrollSchemaTest.php
it('tabel payroll ada dan struktur unik', function () {
    expect(Schema::connection('core')->hasTable('hris_payroll_run'))->toBeTrue();
    // run kedua bulan sama → unique violation
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Hris/PayrollSchemaTest.php`
Expected: FAIL (tabel belum ada)

- [ ] **Step 3: Implement migration + 8 models in `app/Modules/Hris/`**

ULID via `CoreRecord`; `DECIMAL(15,0)` uang; JSON untuk baris TER/BPJS + tunjangan + slip beku; UNIQUE (bulan), (run_id,user_id), (idempotency_key). Rupiah ≥0, persen 0–100 ditegakkan di service (bukan DB).

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/Hris/PayrollSchemaTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Hris/database/migrations/2026_10_30_100000_create_hris_payroll_tables.php app/Modules/Hris/Models/HrisPayroll*.php app/Modules/Hris/Models/HrisGajiStruktur.php app/Modules/Hris/Models/HrisLembur.php app/Modules/Hris/Models/HrisKlaim.php app/Modules/HrisPajakTer.php app/Modules/HrisBpjsTarif.php tests/Feature/Hris/PayrollSchemaTest.php
git commit -m "feat(payroll): migrasi dan model payroll hris"
```

### Task 1: Engine hitung murni (port frontend)

**Files:**
- Create: `app/Modules/Hris/Services/HrisPayrollHitung.php`
- Create: `app/Modules/Hris/Services/HrisPayrollTabel.php` (TER/BPJS versioned loader)
- Test: `tests/Unit/HrisPayrollHitungTest.php`

**Interfaces:**
- Consumes: array `pengaturan` (Task 0 isi JSON: tarifLemburJam, maksLemburJamHari, pembagiJam, overtimeLeaveJam, cutOffTanggal, pembulatan, plafonKlaim, thrHMinus, bankUtama, dendaProbation, jabatanEligible) + tabel TER/BPJS tahun berjalan.
- Produces:
  - `HrisPayrollHitung::hitung(array $struktur, array $hadir, array $pengaturan): array` // slip: pokok, tunjangan rinci, lembur flat, klaim, THR, PPh TER gross-up 3-pass, BPJS, denda probation, rapel, THP bulat ratusan
  - `tarifLemburFlat(jam, tarif)`, `dasarPerJam(gaji, pembagi)`, `overtimeLeave(jam, ambang)`, `hitungTHR(gaji, bulanKerja)`, `bulatkanRatusan(n)` (=3299850→3299900, nearest-hundred)

- [ ] **Step 1: Write the failing test**

```php
it('flat 2 jam = 20000, THR 6 bulan = setengah gaji', function () {
    expect(HrisPayrollHitung::tarifLemburFlat(2, 10000))->toBe(20000);
    expect(HrisPayrollHitung::hitungTHR(3000000, 6))->toBe(1500000);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Unit/HrisPayrollHitungTest.php`
Expected: FAIL (kelas belum ada)

- [ ] **Step 3: Implement `HrisPayrollHitung.php` + `HrisPayrollTabel.php`**

Port 1:1 dari `hitung.ts` worktree frontend: A1 rinci, A2 net-up gross-up 3-pass, A3 matriks pajak/BPJS, A4 makan gabung + ratusan, B1 flat + leave, B2 /pembagi, D1 TER + Desember, D2 BPJS berversi, D3 THR, E1 cut-off, E2 prorata tunggal + denda probation, F2 rapel. Tanpa query DB di fungsi hitung (data di-pass Valerie).

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Unit/HrisPayrollHitungTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Hris/Services/HrisPayrollHitung.php app/Modules/Hris/Services/HrisPayrollTabel.php tests/Unit/HrisPayrollHitungTest.php
git commit -m "feat(payroll): engine hitung net-up port frontend"
```

### Task 2: Struktur + pengaturan endpoints

**Files:**
- Create: `app/Modules/Hris/Http/V1/HrisPayrollStrukturController.php`
- Create: `app/Modules/Hris/Services/HrisPayrollStrukturService.php`
- Modify: `app/Modules/Hris/routes/v1.php` (grup `payroll/struktur`, `payroll/pengaturan`)
- Test: `tests/Feature/Hris/PayrollStrukturTest.php`

**Interfaces:**
- Consumes: Task 0 models; `HrisLingkup::assertHr` untuk tulis.
- Produces:
  - `GET /hris/payroll/pengaturan` / `PUT /hris/payroll/pengaturan` (HR; validasi rentang+integer di service: persen 0–100, rupiah ≥0, cut-off int 1–31)
  - `GET /hris/payroll/struktur?user_id=` / `PUT /hris/payroll/struktur/{user_id}` (HR; pokok+tunjangan rinci + flag pajak/bpjs + bank/npwp/ptkp/probation)
  - Audit tiap simpan (tanpa nominal? pengaturan berisi tarif — audit diff field lama→baru, tanpa data gaji individu)

- [ ] **Step 1: Write the failing test**

```php
it('HR simpan struktur rinci, kru 403', function () {
    // PUT struktur dummy Rp 3jt → 200; token kru → 403
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Hris/PayrollStrukturTest.php`
Expected: FAIL (route 404)

- [ ] **Step 3: Implement controller + service + routes**

Controller shape-only (`pokok numeric|min:0`, `user_id required`); service: sanitasi TER/BPJS per baris, validasi rentang, audit diff. Kru: `GET /hris/payroll/struktur/saya` read-only milik sendiri (untuk preview ESS? cukup 403 bila bukan miliknya).

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/Hris/PayrollStrukturTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Hris/Http/V1/HrisPayrollStrukturController.php app/Modules/Hris/Services/HrisPayrollStrukturService.php app/Modules/Hris/routes/v1.php tests/Feature/Hris/PayrollStrukturTest.php
git commit -m "feat(payroll): endpoint struktur dan pengaturan"
```

### Task 3: Lembur endpoints

**Files:**
- Create: `app/Modules/Hris/Http/V1/HrisLemburController.php`
- Create: `app/Modules/Hris/Services/HrisLemburService.php`
- Modify: `app/Modules/Hris/routes/v1.php`
- Test: `tests/Feature/Hris/PayrollLemburTest.php`

**Interfaces:**
- Consumes: Task 1 engine + pengaturan + `HrisRequestService` idempotency + antrean `MENUNGGU` (blokir kunci run).
- Produces:
  - `POST /hris/lembur` (kru; tanggal, mulai, selesai, alasan, pra_setuju WAJIB true — tanpa pra-setuju → 422; idempotency_key)
  - `POST /hris/lembur/{id}/kepala` + `/hr` (approve 2-tahap; jabatan eligible; maks 4 jam/hari; tanggal merah wajib dispensasi)
  - Validasi di submit path (jangan hanya tombol UI); cut-off → bulan run ikut `pengaturan.cutOffTanggal`

- [ ] **Step 1: Write the failing test**

```php
it('tanpa pra-setuju ditolak 422; >4 jam ditolak', function () { /* ... */ });
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Hris/PayrollLemburTest.php`
Expected: FAIL

- [ ] **Step 3: Implement controller + service + routes**

`lockForUpdate` pada idempotency lookup; status `MENUNGGU_KEPALA → MENUNGGU_HR → DISETUJUI/DITOLAK`; settled keluar antrean. Jabatan eligible tersimpan di pengaturan (HR ubah via Task 2).

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/Hris/PayrollLemburTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Hris/Http/V1/HrisLemburController.php app/Modules/Hris/Services/HrisLemburService.php app/Modules/Hris/routes/v1.php tests/Feature/Hris/PayrollLemburTest.php
git commit -m "feat(payroll): endpoint lembur approve 2-tahap"
```

### Task 4: Klaim endpoints

**Files:**
- Create: `app/Modules/Hris/Http/V1/HrisKlaimController.php`
- Create: `app/Modules/Hris/Services/HrisKlaimService.php`
- Modify: `app/Modules/Hris/routes/v1.php`
- Test: `tests/Feature/Hris/PayrollKlaimTest.php`

**Interfaces:**
- Consumes: pengaturan.plafonKlaim + cutOffTanggal; idempotency; antrean.
- Produces:
  - `POST /hris/klaim` (kru; kategori BBM/parkir/ATK/medis/dinas, nominal, struk_nama WAJIB — tanpa struk → 422; idempotency_key)
  - `POST /hris/klaim/{id}/kepala` + `/hr` (plafon/bulan incl. pending; cut-off → bulan run)
  - Kasbon/bonus: TIDAK dibuat (tunda; catat 404/SegeraHadir di docs)

- [ ] **Step 1: Write the failing test**

```php
it('tanpa struk ditolak 422; melebihi plafon ditolak', function () { /* ... */ });
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Hris/PayrollKlaimTest.php`
Expected: FAIL

- [ ] **Step 3: Implement controller + service + routes**

Server re-validasi (bukan hanya UI); plafon hitung incl. pending; settled keluar antrean.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/Hris/PayrollKlaimTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Hris/Http/V1/HrisKlaimController.php app/Modules/Hris/Services/HrisKlaimService.php app/Modules/Hris/routes/v1.php tests/Feature/Hris/PayrollKlaimTest.php
git commit -m "feat(payroll): endpoint klaim struk-wajib plafon"
```

### Task 5: Run payroll (draft → review → kunci + THR + rapel + bank)

**Files:**
- Create: `app/Modules/Hris/Http/V1/HrisPayrollRunController.php`
- Create: `app/Modules/Hris/Services/HrisPayrollRunService.php`
- Modify: `app/Modules/Hris/routes/v1.php`
- Test: `tests/Feature/Hris/PayrollRunTest.php`

**Interfaces:**
- Consumes: Task 1–4 + `HrisPeriodeKunci` + `kunciRun` transaksional + `tambahRapel`.
- Produces:
  - `POST /hris/payroll/run/{bulan}/susun` (HR; draft dari struktur + lembur/klaim approved + kehadiran per-baris + rapel + THR jendela)
  - `POST /hris/payroll/run/{bulan}/setuju` (Finance + sidik_draf; perubahan input gugurkan setuju + audit)
  - `POST /hris/payroll/run/{bulan}/kunci` (pemilik; tolak antrean non-kosong 422, tolak tanpa setuju; snapshot imutabel per (run,user))
  - `POST /hris/payroll/run/{bulan}/rapel` (selisih → bulan berikut; target terkunci ditolak)
  - `GET /hris/payroll/run/{bulan}/bank` (CSV dari snapshot bila terkunci; kolom bank multi-bank)
  - `GET /hris/payroll/run/{bulan}/export` (xlsx snapshot)

- [ ] **Step 1: Write the failing test**

```php
it('kunci tolak antrean non-kosong 422; bank dari snapshot', function () { /* ... */ });
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Hris/PayrollRunTest.php`
Expected: FAIL

- [ ] **Step 3: Implement controller + service + routes**

Satu sumber snapshot (hindari duplikasi key); `lockForUpdate` pada run; sidik_draf = hash input; setuju tersimpan + audit; ekspor baca snapshot bila terkunci.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/Hris/PayrollRunTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Hris/Http/V1/HrisPayrollRunController.php app/Modules/Hris/Services/HrisPayrollRunService.php app/Modules/Hris/routes/v1.php tests/Feature/Hris/PayrollRunTest.php
git commit -m "feat(payroll): run draft-review-kunci bank THR"
```

### Task 6: Slip ESS + laporan + gate

**Files:**
- Create: `app/Modules/Hris/Http/V1/HrisSlipController.php`
- Create: `app/Modules/Hris/Services/HrisSlipService.php`
- Modify: `app/Modules/Hris/routes/v1.php`
- Test: `tests/Feature/Hris/PayrollSlipTest.php`

**Interfaces:**
- Consumes: snapshot Task 5 + audit buka.
- Produces:
  - `GET /hris/slip?bulan=` (kru; exact user_id milik sendiri; orang lain → 403; null bila tak ada — tanpa tebak-nama)
  - `GET /hris/payroll/laporan?bulan=&divisi=` (HR; total gaji+lembur+klaim+THR+rapel+bonus+BPJS perusahaan; divisi exact match, tak-terpetakan → "—")
  - Audit buka slip/laporan (tanpa nominal)

- [ ] **Step 1: Write the failing test**

```php
it('slip orang lain 403; laporan total mencakup rapel', function () { /* ... */ });
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Hris/PayrollSlipTest.php`
Expected: FAIL

- [ ] **Step 3: Implement controller + service + routes**

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/Hris/PayrollSlipTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Hris/Http/V1/HrisSlipController.php app/Modules/Hris/Services/HrisSlipService.php app/Modules/Hris/routes/v1.php tests/Feature/Hris/PayrollSlipTest.php
git commit -m "feat(payroll): slip ESS laporan gate"
```

### Task 7: OpenAPI + docs + pin test

**Files:**
- Modify: `docs/api/openapi.json` (path payroll/lembur/klaim/slip + schemas)
- Modify: `docs/api/hris.md` (seksi payroll: endpoint + kode error + contoh)
- Modify: `tests/Unit/HrisOpenApiTest.php` (pin komponen baru bila pola pin dipakai)
- Test: `php tools/openapi-check.php` + `php artisan test tests/Unit/HrisOpenApiTest.php`

**Interfaces:**
- Consumes: routes Task 2–6.
- Produces: openapi sinkron dengan route (check hijau); docs contoh request/response dummy.

- [ ] **Step 1: Run check to verify it fails**

Run: `php tools/openapi-check.php`
Expected: FAIL (route baru belum terdokumentasi)

- [ ] **Step 2: Update openapi.json + hris.md + pin test**

- [ ] **Step 3: Run checks to verify they pass**

Run: `php tools/openapi-check.php && php artisan test tests/Unit/HrisOpenApiTest.php`
Expected: PASS

- [ ] **Step 4: Commit**

```bash
git add docs/api/openapi.json docs/api/hris.md tests/Unit/HrisOpenApiTest.php
git commit -m "docs(payroll): openapi dan kontrak hris"
```

### Task 8: Verifikasi modul + serah terima frontend

**Files:**
- Modify: bila temuan (fix langsung, tes ikut).
- Create: `docs/modules/payroll-hris.md` (catatan integrasi: adapter frontend → endpoint baru, `gen:api` regen, sisa manual: browser + CSV Talenta nyata, auto-pull absensi follow-up)

**Interfaces:**
- Consumes: Task 0–7.
- Produces: `php artisan test tests/Feature/Hris/Payroll*Test.php tests/Unit/HrisPayrollHitungTest.php tests/Unit/HrisOpenApiTest.php` hijau; doc integrasi.

- [ ] **Step 1: Run touched-module suite**

Run: `php artisan test tests/Feature/Hris/PayrollSchemaTest.php tests/Feature/Hris/PayrollStrukturTest.php tests/Feature/Hris/PayrollLemburTest.php tests/Feature/Hris/PayrollKlaimTest.php tests/Feature/Hris/PayrollRunTest.php tests/Feature/Hris/PayrollSlipTest.php tests/Unit/HrisPayrollHitungTest.php tests/Unit/HrisOpenApiTest.php`
Expected: PASS semua

- [ ] **Step 2: Write integration doc + commit**

```bash
git add docs/modules/payroll-hris.md
git commit -m "docs(payroll): integrasi frontend dan sisa manual"
```
