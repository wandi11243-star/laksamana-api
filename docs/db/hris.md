# HRIS in `core`

Greenfield module (Talenta replacement, ADR-0009/0010): attendance,
leave, roster, people and hiring. Unlike the cut-over modules this file
describes, HRIS has **no legacy import** — there is no legacy
database/table/field mapping and no `legacy_id` composite rules here.
Every business table below carries the ADR-0003 technical columns
(`ulid id` PK, `created_by`/`updated_by` → `user` `SET NULL`, integer
`version`, `created_at`/`updated_at`); they are left out of the diagram
unless a table deviates. No table below uses `deleted_at` except where
noted.

Migrations (all on the `core` connection, apply in order after reviewing
`php artisan migrate:status`):

| Batch | Migration | Creates |
|---|---|---|
| B1 attendance | `2026_10_15_090000_create_hris_tables.php` | `hris_ketukan`, `hris_lokasi`, faces, settings, audit |
| B2 leave | `2026_10_15_100000_create_hris_b2_tables.php` | `hris_kalender`, `hris_saldo_mutasi`, `hris_pengajuan` |
| B3 people-score | `2026_10_15_110000_create_hris_b3_tables.php` | meal, discipline, KPI, score |
| B4 attention | `2026_10_15_120000_create_hris_b4_tables.php` | reminders, geofence |
| B5 manpower | `2026_10_15_130000_create_hris_b5_tables.php` | `hris_permintaan_tenaga`, `hris_lowongan`, `hris_pelamar`, `hris_screening` |
| Recruitment Phase 2 | `2026_11_09_120000_create_hris_recruitment_phase_two.php` | `hris_kandidat`, `hris_lamaran`, `hris_lamaran_riwayat` |
| Recruitment Phase 4 | `2026_11_21_100000_add_karir_website_to_hris_recruitment.php` | `hris_karir_undangan`, `hris_karir_persetujuan`; public copy on `hris_divisi`/`hris_lowongan`, form snapshot and receipt on `hris_lamaran` |
| B6 coordination | `2026_10_15_140000_create_hris_b6_tables.php` | tickets, onboarding |
| faces | `2026_10_17_090000_add_info_to_hris_ketukan.php`, `2026_10_21_090000_add_blok_to_hris_ketukan.php`, `2026_10_21_100000_add_shift_bawaan_to_hris_karyawan.php` | ketukan info/blocks, `shift_bawaan` |
| org | `2026_10_20_090000_create_hris_karyawan_tables.php` | `hris_karyawan`, `hris_karyawan_riwayat`, `hris_divisi`, `hris_divisi_kepala`, `hris_jabatan`, `hris_jabatan_level` |
| announce | `2026_10_22_090000_create_hris_pengumuman_tables.php` | `hris_pengumuman`, `hris_pengumuman_divisi`, `hris_pengumuman_grant` |
| profile | `2026_10_23_090000_create_hris_perubahan_profil_table.php` | `hris_perubahan_profil` |
| shift change | `2026_10_24_090000_create_hris_ubah_shift_tables.php` | `hris_ubah_shift` (+ events/fingerprints, see migration) |
| corrections | `2026_10_26_090000_create_hris_koreksi_absen.php`, `2026_10_26_100000_add_blok_to_hris_koreksi_absen.php` | `hris_koreksi_absen` |
| roster | `2026_10_26_090000_create_hris_roster_status.php`, `2026_10_27_090000_create_hris_roster_simpan.php` | `hris_roster_status`, `hris_roster_simpan`, `hris_roster_event` |
| idempotency | `2026_10_28_090000_add_idempotency_key_to_hris_pengajuan.php` | `idempotency_key` on `hris_pengajuan` |
| Talenta roster import | `2026_11_20_100000_create_hris_roster_impor.php`, `2026_11_20_110000_allow_talenta_roster_events.php` | durable import journal, per-cell before/target snapshots, shared explicit mappings, append-only import event source |
| leave policy | `2026_10_29_000001_create_hris_izin_policy.php` | `hris_izin_policy`, `hris_izin_tahap`, `hris_pengajuan_tahap` |

(`2026_10_16_000001_drop_hris_push_tables.php` removed the provisional
`hris_push_token` table; push reminders are driven by `hris:harian`
instead. `2026_10_26_…` and `2026_10_27_…` share a date prefix but are
independent features — order inside the day follows the filename.)

### Talenta roster import

`hris_roster_impor` stores normalized validated rows (never the uploaded XLSX), payload digest,
actor, preview token/version, state, `simpan_id`/`undo_simpan_id`, and durable Jadwal undo receipt.
The undo receipt stays attached after success as immutable audit evidence. `NO_CHANGES` records an
idempotent preview with no Jadwal save. `hris_roster_impor_sel`
stores the before snapshot and expected fingerprint for each imported cell before Jadwal is
called. Legacy Jadwal uses an `APPLYING` saga plus its `HRIS-IMPORT:<operationId>` write marker;
core Jadwal shares the same core transaction as journal finalization. `hris_roster_impor_pemetaan`
stores explicit Talenta employee ID and source-shift mappings, with a monotonically increasing
version. Mappings are shown for review on each import; source cells are checked against the
existing Jadwal shift hours and non-work flag before they can be included.

States: `PREVIEW → APPLYING → APPLIED → UNDOING → UNDONE`, or `PREVIEW → NO_CHANGES`; interrupted or ambiguous work is
`NEEDS_REVIEW`. `UNDOING` never auto-retries because deleting a cell that was originally absent
has no durable marker in legacy Jadwal after the delete.

## ERD — leave, policy and roster saves

```mermaid
erDiagram
    user ||--o{ hris_pengajuan : "files"
    user ||--o{ hris_saldo_mutasi : "earns/spends"
    hris_pengajuan ||--o{ hris_pengajuan_tahap : "freezes"
    hris_izin_policy ||--o{ hris_izin_tahap : "orders"
    hris_izin_tahap }o--|| hris_pengajuan_tahap : "snapshotted as"
    hris_pengajuan }o--|| hris_saldo_mutasi : "deducts via sumber (no FK)"
    hris_roster_simpan ||--o{ hris_roster_event : "groups (simpan_id)"
    hris_roster_impor ||--o{ hris_roster_impor_sel : "before/target cells"

    hris_pengajuan {
        ulid id PK
        string user_id FK
        string user_ulid
        string jenis "CUTI|PH|IZIN"
        date tgl_mulai
        date tgl_selesai
        int hari
        string alasan
        string lampiran_path "null = none"
        string lampiran_nama
        string lampiran_mime
        string status "MENUNGGU|MENUNGGU_HRD|DISETUJUI|DITOLAK|DIBATALKAN"
        string head_oleh_id
        string head_oleh
        bigint head_at
        string head_nota
        string hrd_oleh_id
        string hrd_oleh
        bigint hrd_at
        string hrd_nota
        string idempotency_key "null = legacy"
    }
    hris_izin_policy {
        ulid id PK
        string divisi_id "null = global default"
        string jenis "CUTI|PH|IZIN"
        string nama
        bool aktif
        int prioritas
    }
    hris_izin_tahap {
        ulid id PK
        ulid policy_id FK "CASCADE"
        int urutan
        string peran "ATASAN_LANGSUNG|KEPALA_DIVISI|HR|FINANCE|ORANG_TERTENTU"
        string aturan "SATU_CUKUP|SEMUA_HARUS_SETUJU"
        int min_hari "null = every length"
        string orang_user_id "ORANG_TERTENTU only"
    }
    hris_pengajuan_tahap {
        ulid id PK
        ulid pengajuan_id FK "CASCADE"
        int urutan
        string peran
        string aturan
        string status "MENUNGGU|DISETUJUI|DITOLAK"
        string oleh_id
        string nota
        string orang_user_id "frozen decider"
        bigint diputus_at
    }
    hris_saldo_mutasi {
        ulid id PK
        string user_id FK
        string jenis "CUTI|PH"
        int delta "signed"
        date tanggal
        date kedaluwarsa "null = no expiry"
        string sumber "earn|approve|adjust|import|hangus…"
        string catatan
    }
    hris_kalender {
        ulid id PK
        date tanggal UK
        string nama
        string jenis "null = libur nasional"
    }
    hris_roster_simpan {
        ulid id PK
        ulid simpan_id "batch handle"
        date tanggal_dari
        date tanggal_sampai
        json divisi
        string aktor
        string aktor_user_id
        string peran "HR|KEPALA"
        string catatan
        int jumlah_isi
        int jumlah_hapus
        int jumlah_berubah
        bigint waktu
    }
    hris_roster_impor {
        ulid id PK
        string operation_id UK
        char payload_hash
        string actor_id
        date tanggal_dari
        date tanggal_sampai
        string status "PREVIEW|NO_CHANGES|APPLYING|APPLIED|UNDOING|UNDONE|NEEDS_REVIEW"
        json source_rows "normalized, no source workbook"
        json mappings
        json issues
        int preview_version
        char preview_token
        json receipt "undo proof"
        ulid simpan_id "import roster save journal"
        ulid undo_simpan_id "separate undo roster save journal"
        string needs_review_reason
    }
    hris_roster_impor_sel {
        ulid id PK
        ulid impor_id FK "CASCADE"
        string user_id
        date tanggal
        char expected_hash
        json before_cell "nullable = originally absent"
        json target_cell
        string divisi
        string sumber_kode
        int version
    }
    hris_roster_impor_pemetaan {
        ulid id PK
        string jenis "KARYAWAN|SHIFT"
        string kunci_sumber
        string nilai_target
        int version
        string aktor_user_id
    }
```

`hris_roster_event` is the append-only per-cell log behind the save
header above: one row per changed cell with before/after snapshots,
`PENGAJUAN` for approval writes versus `EDIT_MANUAL` for human roster
edits (the cuti lock in `HrisRosterService::simpan()` tells them apart).
`hris_roster_status` tracks month completion per division
(`bulan`, `divisi_id`, `selesai_at`, `selesai_oleh*`, `version`).

## Other tables (purpose + where defined)

- Org: `hris_karyawan` (+`shift_bawaan`), `hris_karyawan_riwayat`,
  `hris_divisi`, `hris_divisi_kepala`, `hris_jabatan`,
  `hris_jabatan_level` — `…_karyawan_tables.php`.
- Attendance: `hris_ketukan` (punches + face/GPS proof columns),
  `hris_lokasi`, faces tables, `hris_pengaturan` (key-value HR settings),
  `hris_periode`, `hris_audit` — base + ketukan alters above.
- Uang makan: `hris_tarif_uang_makan`, `hris_rekap_uang_makan` — B3.
- Payroll pay changes: `hris_gaji_perubahan` (`user_id`, `berlaku_bulan` `YYYY-MM`,
  `berlaku_tanggal` nullable date, `pokok`, `tunjangan` JSON, `alasan`, `oleh`;
  unique `(user_id, berlaku_bulan)`: one change per person per month).
  `berlaku_tanggal` (`2026_11_06_120000_add_berlaku_tanggal_to_hris_gaji_perubahan`,
  additive) is the first day of the new package inside `berlaku_bulan`; `NULL`
  means it pays in full from the 1st, which is every row written before it existed.
  How a dated row pays is the `pergantianGaji` payroll setting, never stored per row.
- Disiplin/score: `hris_pelanggaran`, `hris_skor`, `hris_skor_formula`,
  KPI (`hris_kpi_template`, `hris_kpi_item`, `hris_kpi_realisasi`),
  `hris_penilaian_atasan` — B3.
- Hiring: `hris_permintaan_tenaga`, `hris_lowongan`, `hris_kandidat`,
  `hris_lamaran`, `hris_lamaran_riwayat`, `hris_pelamar` and
  `hris_screening` (unused since Phase 2; cleanup later), onboarding (`hris_onboarding`,
  `hris_onboarding_template`, `hris_onboarding_langkah`) — B5/B6.

Recruitment Phase 1 adds `jenis_kerja`, `jumlah_final`, `alasan_ubah`, and
`biaya_per_orang` to `hris_permintaan_tenaga`. It adds `divisi`, `jenis_kerja`,
`jumlah`, `biaya_per_orang`, `deskripsi`, `tutup_tgl`, `terbit_at`, and
`terbit_oleh` to `hris_lowongan`; `DRAF` is a new lowongan status. The additive
migration `2026_11_07_120000_update_hris_recruitment_phase_one` maps existing
`MENUNGGU_OWNER` rows to `MENUNGGU_SETUJU`. The `owner_oleh`, `owner_at`, and
`owner_nota` columns remain as the stored approval history.
Recruitment Phase 2 tables (migration `2026_11_09_120000_create_hris_recruitment_phase_two`):

- `hris_kandidat`: `id` ULID PK; `nama` varchar(120), indexed; `hp` encrypted text;
  `hp_hash` char(64), indexed and not unique; nullable encrypted `email`, nullable
  `domisili` varchar(120), `catatan` varchar(1000), nullable JSON `tag`,
  `sumber_awal` varchar(16), `terakhir_aktif_at` bigint indexed,
  nullable `hapus_setelah` date indexed. Standard CoreRecord columns apply.
- `hris_lamaran`: `id` ULID PK; `kandidat_id` ULID FK to `hris_kandidat.id`
  (RESTRICT); nullable `lowongan_id` ULID FK to `hris_lowongan.id` (RESTRICT;
  null = CV kept for a later vacancy, only in `PRASELEKSI` or `ARSIP`);
  `tahap` varchar(16), `sumber` varchar(16), `catatan` varchar(1000),
  nullable `alasan_tolak` varchar(120), `alasan_catatan` varchar(500), nullable
  `cv_path`/`cv_nama` varchar(190), nullable `teks_cv` long text,
  nullable `diputus_at` bigint. Unique `(kandidat_id, lowongan_id)`; index
  `(lowongan_id, tahap)`. Standard CoreRecord columns apply. `tahap` also takes
  `PRASELEKSI` (on the applicant list, not yet in the pipeline) and `ARSIP`
  (set aside from that list).
- `hris_lamaran_riwayat`: `id` ULID PK; `lamaran_id` ULID FK to
  `hris_lamaran.id` (CASCADE); `dari` varchar(16), `ke` varchar(16),
  `alasan` varchar(120), `catatan` varchar(500), `oleh` varchar(120),
  `waktu` bigint. Index `(lamaran_id, waktu)`. Standard CoreRecord columns apply.
- `hris_lamaran_analisa` (`2026_12_29_100000`): the latest AI reading of a CV; `id` ULID
  PK; `lamaran_id` ULID FK to `hris_lamaran.id` (CASCADE), unique; `hasil` JSON
  (summary and lists), `sidik` char(64) (hash of the CV text), `model`
  varchar(60), `versi_prompt` varchar(20), `oleh` varchar(120), `waktu` bigint.
  Standard CoreRecord columns apply.
- `hris_lamaran_analisa_cocok` (`2026_12_29_100000`): that CV against one vacancy;
  `id` ULID PK; `analisa_id` ULID FK to `hris_lamaran_analisa.id` (CASCADE),
  `lowongan_id` ULID FK to `hris_lowongan.id` (CASCADE), unique together;
  `kelompok` varchar(16), `skor` tinyint, `kriteria` JSON, `sidik` char(64) (hash
  of the position and criteria). Index `(lowongan_id, skor)`. Standard CoreRecord
  columns apply.

`hris_pelamar` and `hris_screening` are unused since Phase 2. They remain in place
and will be cleaned up later in a separate migration.

## Recruitment Phase 3

- `hris_wawancara`: ULID `id`; `lamaran_id` FK to `hris_lamaran.id` (CASCADE);
  `jenis` (`WAWANCARA|COBA_KERJA`), millisecond `mulai_at`, `lokasi`,
  `yang_dibawa`, `status` (`TERJADWAL|HADIR|TIDAK_DATANG|DIBATALKAN`), nullable
  `wa_dibuka_at`, JSON `kriteria` snapshot, `catatan`, nullable `kesimpulan`,
  `dinilai_oleh`, nullable millisecond `dinilai_at`, and `batal_catatan`.
  Indexes `(lamaran_id, mulai_at)` and `(status, mulai_at)`; standard CoreRecord
  columns apply.
- `hris_penawaran`: ULID `id`; `lamaran_id` FK to `hris_lamaran.id` (CASCADE);
  `versi`, `posisi`, `nominal`, `satuan` (`BULAN|HARI|SHIFT`), `tanggal_mulai`,
  `catatan`, `jawaban` (`MENUNGGU|DITERIMA|DITOLAK|DIUBAH`), `jawaban_catatan`,
  nullable millisecond `jawaban_at`; unique `(lamaran_id, versi)` and standard
  CoreRecord columns apply. The offer letter PDF is rendered on demand and is
  not stored in the table.
- `hris_lamaran` conversion fields: `konversi` (`BELUM|SELESAI|PERLU_DILANJUTKAN`),
  nullable `user_id`, `onboarding_id`, `dw_pekerja_id`, and JSON `konversi_langkah`.
- Recruitment settings in `hris_pengaturan`: `rekrutmenTemplatePesan`,
  `rekrutmenKriteriaNilai`, and `rekrutmenLokasiWawancara`; all HR may update them.
- Recruitment Phase 4 (career website), migration `2026_11_21_100000_add_karir_website_to_hris_recruitment.php`:
  - `hris_divisi`: `karir_ringkas` varchar(200) null, `karir_deskripsi` text null.
  - `hris_lowongan`: `slug` varchar(140) null UNIQUE (stable, set when published), `kode_link` varchar(12) null,
    `tampil` varchar(10) default `WEBSITE` (`WEBSITE|LINK`), `tentang_peran`, `tanggung_jawab`,
    `kualifikasi_publik` text null, `waktu_kerja` JSON null (subset of `PAGI|SORE|MALAM|BERGANTIAN`), `usia_min` tinyint null.
  - `hris_lowongan.syarat_wajib` text null (`2026_12_29_110000`): must-haves for Analisa CV, HR only.
  - `hris_lowongan.saring` JSON null (`2026_12_31_100000`): quick screening keywords, lowest education, city, HR only.
  - `hris_lamaran`: `asal` varchar(30) null, `undangan_id` ULID null (indexed, no FK), `formulir` JSON null,
    `kunci_kirim` varchar(64) null UNIQUE, `nomor_sama` boolean default false, `nomor_bukti` varchar(12) null UNIQUE.
  - `hris_karir_undangan`: `kandidat_id` FK (CASCADE), `lowongan_id` null, `lamaran_id` FK null (CASCADE),
    `tujuan` (`LAMAR|LENGKAPI`), `token_hash` char(64) UNIQUE (SHA-256; the token itself is never stored),
    `status` (`MENUNGGU|TERPAKAI|DICABUT`), `dibuat_oleh`, `terpakai_at`, `dicabut_at`.
  - `hris_karir_persetujuan`: `lamaran_id` FK (CASCADE), `kandidat_id` FK (CASCADE), `jenis` (`REKRUTMEN|SIMPAN`),
    `versi`, `teks` (the exact wording shown), `setuju`, `cv_sha256` char(64) null, `waktu` ms, `ip_hash` char(64) null.
    Append-only; deleted together with the Kandidat by retention or HR deletion.
  - Settings `karirPersetujuan` (`{versi, rekrutmen, simpan}`), `karirKontakHr`, `karirInstagram` in `hris_pengaturan`.

- Comms/profile: `hris_pengumuman` (+`_divisi`, +`_grant`),
  `hris_perubahan_profil` — announce/profile migrations.
- Flows with their own tables: `hris_ubah_shift`, `hris_koreksi_absen`
  (see their migration files for the fingerprint/event columns).

When a feature adds a response key to `docs/api/hris.md`, check whether a
column above needs the same treatment here — the two files are twins.

## Kontrak & dokumen (F13)

Migration `2026_11_16_100000_create_hris_kontrak_dokumen.php`; standard CoreRecord
columns (`created_by`, `updated_by`, `version`, timestamps) apply to both tables.
Files live on the private disk under random names; the tables keep only metadata.

- `hris_kontrak`: ULID `id`; `user_id` (same type and meaning as
  `hris_karyawan.user_id`, string 64); `jenis` (`PROBATION|PKWT|PKWTT|MAGANG`),
  `mulai`, nullable `akhir` (null only for PKWTT); nullable `keputusan`
  (`DIPERPANJANG|DIANGKAT|DIAKHIRI`), `diputus_at`, `diputus_oleh`; nullable HR-only
  `catatan`; nullable `berkas_path|nama|mime|sha256|ukuran` (folder `hris-kontrak`);
  `dibuat_oleh`; soft cancel in `dibatalkan_at|oleh` and `alasan_batal`. Never hard-deleted.
  Index `(user_id, mulai)`. The current row is mirrored into
  `hris_karyawan.status_kerja|akhir_kontrak|akhir_percobaan` by `HrisKontrakService`.
- `hris_dokumen`: ULID `id`; `user_id`; `kategori`
  (`KTP|KK|NPWP|BPJS|IJAZAH|SERTIFIKAT|LAINNYA`), `judul` (120), nullable
  `berlaku_sampai`, `catatan`; required `berkas_*` (folder `hris-dokumen`);
  `diunggah_oleh`; soft delete in `dihapus_at|oleh`. Indexes `(user_id)` and
  `(berlaku_sampai)`.


## Delegasi persetujuan (F12)

Migration `2026_11_17_100000_create_hris_delegasi.php`; standard CoreRecord columns
(`created_by`, `updated_by`, `version`, timestamps).

- `hris_delegasi`: ULID `id`; `divisi` (string 64: the Divisi `kode`, the same key
  `HrisLingkup::headDivisi()` returns, i.e. the Jadwal code of a shift Divisi); `divisi_id`
  (HrisDivisi id, used by the single-step flows that key on it); `divisi_nama`, `kepala_nama`,
  `wakil_nama` (name snapshots); `kepala_user_id` (the head represented) and `wakil_user_id`
  (same type as `hris_karyawan.user_id`, string 64); `mulai`, `sampai` (dates, inclusive,
  `sampai >= mulai`, at most 60 days, enforced by the service); `alasan` (200); `dibuat_oleh`;
  soft cancel in `dibatalkan_at|oleh` and `alasan_batal`. Never hard-deleted.
  Indexes `(wakil_user_id, mulai, sampai)` and `(divisi, mulai, sampai)`.
- `hris_pengajuan_tahap` gains nullable `mewakili_id` (64) and `mewakili` (120): the Kepala a
  wakil represented when deciding a Kepala step.

## Akun Pekerja Harian (#427)

Migration `2026_11_18_100000_create_hris_dw_akun.php`; standard CoreRecord columns
(`created_by`, `updated_by`, `version`, timestamps). Awaiting Team B review (core schema).

- `hris_dw_akun`: ULID `id`; `dw_id` (string 64, UNIQUE: the DW module's `dw_pekerja` id, a soft
  link with no FK because that table lives in the DW database; the `dw_*` tables are untouched);
  `login` (string 64, UNIQUE: normalised phone `08…`, or `dw.<dwId>`); `pin_hash` (bcrypt); `aktif`
  (boolean, follows the DW status); `dibuat_oleh` (120). It is the Sanctum token owner of a DW
  (morph alias `dw_akun`, `tokenable_id` = this `id`). A DW is **not** a row of `users`/`user`.
  Never deleted: a removed or inactive DW is `aktif = 0`. No failed-attempt columns: the staff login has
  none either (rate limit in the cache, shared).
