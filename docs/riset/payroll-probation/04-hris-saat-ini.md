# HRIS — Payroll / Gaji Probation vs Tetap + Prorata Bulan Transisi

Repo: /home/dwipapap/Projek/laksamana/laksamana-hris (frontend HRIS, React PWA)
Tanggal: 2026-10-30

## 1. Peta layar & state terkait payroll/biaya gaji & probation

| Layar / route | File | Fungsi |
|---|---|---|
| `/kelola/payroll/struktur` (+ deep-link `?id=:userId` dari Tab Gaji profil) | `apps/web/src/halaman/kelola/PayrollStruktur.tsx:79,99-112` | Form setting gaji per karyawan: Gaji pokok + 4 tunjangan + TER + status + bank/NPWP/PTKP + simulasi denda + preview THP |
| `/kelola/payroll/run` | `apps/web/src/halaman/kelola/PayrollRun.tsx:330` | Susun draf run bulanan: input kehadiran per kru (hadir/hariKerja/alpa/sakit/telat), THR, maker-checker, kunci, rapel |
| `/kelola/payroll/pengaturan` | `apps/web/src/halaman/kelola/PayrollPengaturan.tsx` | Pengaturan global: tarif lembur, denda probation, cut-off, pembulatan, sumberData lokal/server |
| `/kelola/payroll/lembur`, `/klaim`, `/laporan` | `PayrollLembur.tsx`, `PayrollKlaim.tsx`, `PayrollLaporan.tsx` | Proposal lembur/klaim + laporan biaya pemberi kerja |
| Tab `Gaji` di Profil karyawan (read-only) | `apps/web/src/halaman/kelola/karyawan/ProfilKaryawan.tsx:40,164-186,486-499,662-746` | Ringkasan struktur + link `Ubah di Struktur gaji` → `/kelola/payroll/struktur?id=...` (`:701,728`) |
| Slip saya (kru) | `apps/web/src/halaman/SlipGaji.tsx:63,199` | Baca slip bulan; baris `Denda probation` (`:199`) |
| Routes | `apps/web/src/App.tsx:123-128` | 6 route payroll di bawah `<PenjagaPayroll>` |

State/store:
- Struktur gaji: `lib/payroll-store/simpan.ts:69,176-191` (`struktur: Record<userId, StrukturGaji>`, `simpanStruktur/ambilStruktur`), dummy Rp 3jt (`strukturDummy :126`).
- Meta non-gaji per karyawan (status/bank/rekening/npwp/ptkp): `PayrollStruktur.tsx:21-58` (`MetaStruktur`, `KUNCI_META='hris_payroll_meta_v1'`, `bacaMeta/simpanMeta`).
- Engine: `lib/payroll/hitung.ts:19-50` (`StatusKaryawan='probation'|'tetap'`, `StrukturGaji`, `HitungInput.prorataHari?`, `statusKaryawan`), `hitungGaji :130-222`.
- Pengaturan global: `lib/payroll-store/pengaturan.ts:20-22,67,106,226,257-260,322-323` (`dendaProbation {aktif, telatPerKejadian, alpaPerHari}` + validasi non-negatif).
- Transport adapter lokal/server: `lib/payroll-api.ts:1-23,60-94,171-191,309-316,598-634` (`payrollApi.get/post`, `petakanServer`, `pakaiServer()`, `petakanStruktur`, `muatStrukturServer`, `simpanStrukturServer`).
- Server ops run: `susunRunServer/post /runs/:bulan/susun`, `setujuRunServer`, `kunciRunServer`, `rapelRunServer`, `muatSlipServer GET /slip?bulan=`, `muatLaporanServer` (`payroll-api.ts:644-708`).
- Validasi form: `PayrollStruktur.tsx:224-229` (semua nominal finite & >= 0 → `Nominal rupiah tidak boleh negatif.`).

## 2. Jawaban eksplisit

### (a) Apakah UI memungkinkan input gaji probation dan gaji tetap terpisah?
**Tidak — FAKTA (ada di kode).** Hanya ada SATU struktur gaji per karyawan:
- Satu field `Gaji pokok` (`PayrollStruktur.tsx:363-366`) + 4 tunjangan (`:379-405`), satu `kategoriTer` (`:367-378`).
- Satu toggle `Status karyawan`: `Probation (denda aktif)` vs `Lulus (tetap)` (`:412-423`), disimpan sebagai `meta.status: StatusKaryawan` lokal atau `probation: boolean` ke server (`:138,238`, `payroll-api.ts:609-631`).
- Toggle itu HANYA mengaktifkan denda (`hitung.ts:183-185`: `dendaTelat/dendaAlpa` bila `statusKaryawan==='probation' && pengaturan.dendaProbation.aktif`), tidak memilih set angka gaji yang berbeda. Tidak ada field `gaji_probation/pokok_probation/gaji_tetap` di form, `StrukturGaji` (`hitung.ts:22-29`), `MetaStruktur` (`:21-27`), `HrisGajiStruktur` (`packages/api/src/generated.ts:4517-4527`: `pokok, tunjangan[], bank_nama/no, npwp, ptkp, probation`), maupun request PUT (`generated.ts:10469-10480`: `pokok?, tunjangan?, ..., probation?`).
- Tab Gaji profil juga hanya menampilkan satu set angka + `Status: Probation/Tetap` (`ProfilKaryawan.tsx:704-715,731-743`).
- ASUMSI (bukan fakta kode): jika kebutuhan bisnis = nominal berbeda saat probation vs lulus, maka HR hari ini harus menimpa manual angka pokok saat status berubah (rapel/koreksi via layar Run), karena tidak ada dua slot.

### (b) Adakah tampilan/logika prorata bulan transisi (pindah probation→tetap di tengah bulan)?
**Tidak ada logika transisi/blend dua tarif — FAKTA.**
- Yang ada hanya prorata kehadiran umum (bukan prorata status):
  - Engine: `faktorProrata = hariDibayar/hariKerja`, `hariDibayar = min(prorataHari ?? hadir, hariKerja)` (`hitung.ts:139-143`); seluruh komponen digandakan faktor yang sama (`:144-148`).
  - Layar Run (lokal): tabel `Kehadiran & THR per kru` hanya mengedit `hadir/hariKerja/alpa/sakit/telat` (+ masa kerja THR & toggle THR) (`PayrollRun.tsx:71,76-89,762-816`); tidak ada kolom `prorata_hari` override di UI lokal. Komentar TODO: tarik otomatis dari absensi/roster menyusul (`:73-75,236-240`).
  - Mode server: `susunRunServer(bulan, {hari_raya, baris[]})` mendukung `baris[].prorata_hari` per kru (`payroll-api.ts:644-665`), dan slip server membawa `hadir, hari_kerja, masa_kerja_bulan` (`payroll-api.test.ts:163-165`, `SLIP_SERVER`), tapi UI `PayrollRun.tsx:356-360` hanya mengirim `{hari_raya}` — TIDAK mengirim `baris[]` kustom (hadir/prorata/telat/alpa/masa kerja) ke server. Jadi override prorata server tidak terpakai dari UI ini.
  - Slip server yang dipetakan selalu `faktorProrata: 1` (frozen snapshot, tanpa recompute) (`payroll-api.ts:436`).
  - Status per baris bersifat tunggal per run (`susunRun`: `statusKaryawan: meta.status` di `:275`; sidik draf mencakup `bacaMeta(id).status` di `:323`).

### (c) Ke endpoint laksamana-api apa ia bicara untuk data ini?
Transport: `payrollApi` → `klien` (Bearer `hris_token`) bila `pengaturan.sumberData==='server'`, else localStorage (`payroll-api.ts:1-5,189-191`). Peta lokal→server (`:6-22,60-94`):

| Operasi UI | Panggilan lokal | Endpoint laksamana-api (server) | Bukti |
|---|---|---|---|
| Muat struktur 1 kru | `muatStrukturServer(id)` → `payrollApi.get('/struktur/:id')` | `GET /hris/payroll/struktur?user_id=:id` | `payroll-api.ts:69-74,598-602`; dipakai `PayrollStruktur.tsx:130` |
| Simpan struktur | `simpanStrukturServer(id, struktur, {bank,rekening,npwp,ptkp,probation})` → `POST /struktur/:id` | `PUT /hris/payroll/struktur/:user_id` body `{pokok, tunjangan[{nama,nominal,kena_pajak,kena_bpjs}], bank_nama, bank_no, npwp, ptkp, probation}` | `payroll-api.ts:72-74,612-634`; dipakai `:233`; OpenAPI `generated.ts:10460-10480`, skema `4517-4527` |
| Susun draf run | `susunRunServer(bulan, {hari_raya})` → `POST /runs/:bulan/susun` | `POST /hris/payroll/run/:bulan/susun` body `{hari_raya?, baris?[{user_id, hadir?, hari_kerja?, prorata_hari?, telat_kali?, alpa_hari?, masa_kerja_bulan?, thr_manual?}]}` | `payroll-api.ts:76-82,644-665`; dipakai `PayrollRun.tsx:356-360` |
| Setuju Finance | `setujuRunServer(bulan)` | `POST /hris/payroll/run/:bulan/setuju` | `:667-671,474-491` |
| Kunci owner | `kunciRunServer(bulan)` | `POST /hris/payroll/run/:bulan/kunci` (422 belum_disetujui/antrean, 409 terkunci) | `:673-677,521-546`; test `payroll-api.test.ts:218-234` |
| Rapel koreksi | `rapelRunServer(bulan,{user_id,selisih,alasan?})` | `POST /hris/payroll/run/:bulan/rapel` | `:685-694,606-630` |
| Slip saya | `muatSlipServer(bulan)` | `GET /hris/slip?bulan=` | `:84-86,696-701`; dipakai `SlipGaji.tsx:13` |
| Laporan | `muatLaporanServer(bulan, divisi?)` | `GET /hris/payroll/laporan?bulan=&divisi=` | `:87-89,703-708` |
| Cari karyawan / kepala identitas | `klien.get` langsung | `GET /hris/kelola/karyawan?status=aktif&q=` dan `GET /hris/kelola/karyawan/:id` | `PayrollStruktur.tsx:114-118,158-162` |
| Local-only (tidak ada endpoint; throw di mode server) | daftar `/runs`, `GET /runs/:bulan`, `/rapel` total, `/antrean`, `/audit` | — | `payroll-api.ts:21-22,93,131-168` |

Catatan: `petakanStruktur` (`payroll-api.ts:338-384`) memetakan `tunjangan[]` bebas server ke 4 slot lokal via pencocokan nama (`kunciTunjangan :329-336`), dan `kategoriTer` selalu default `'A'` karena backend tidak membawa kategori TER (`:374-376`).

## 3. Bukti per layar/field/endpoint (ringkas)
- Form gaji: `PayrollStruktur.tsx:360-407` (Komponen gaji), `:409-458` (Status & bank), `:460-473` (Simulasi denda), `:475-504` (Preview), `:217-254` (simpan + validasi).
- Status type: `hitung.ts:19`, `PayrollStruktur.tsx:26,43,138,195,238,416-422`.
- Denda hanya probation: `hitung.ts:183-185`; pengaturan: `payroll-store/pengaturan.ts:20-22,106,257-260,322-323`; test: `hitung.test.ts:111-124`.
- Prorata: `hitung.ts:41-42,139-148,72`; `PayrollRun.tsx:63-89,258-282`; `payroll-api.ts:436,644-656`.
- Endpoint map: `payroll-api.ts:6-22,60-94`; kontrak TS: `packages/api/src/generated.ts:4517-4527,10460-10480`.
- Tab Gaji read-only: `ProfilKaryawan.tsx:164-186,662-746`.
- Deep-link Tab Gaji → Struktur: `PayrollStruktur.tsx:99-112`, `ProfilKaryawan.tsx:700-702,727-729`.
