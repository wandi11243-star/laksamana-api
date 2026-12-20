-- Ruang untuk data pribadi karyawan yang dienkripsi (Des 2026).
-- Sama dengan migrasi 2026_12_20_100000_widen_hris_data_pribadi_for_encryption,
-- untuk dijalankan manual di phpMyAdmin pada database CORE (deploy tidak menjalankan migrasi).
--
-- SEBELUM MENJALANKAN:
--   1. Backup dulu tabel hris_karyawan dan hris_gaji_struktur (Export di phpMyAdmin).
--   2. Simpan salinan APP_KEY dari file .env server di tempat aman di luar server.
--      Data yang sudah dienkripsi HANYA bisa dibuka dengan APP_KEY itu.
--
-- Setelah ini dijalankan, server mulai mengenkripsi data baru dalam ~10 menit,
-- dan job harian (01:50 WIB) mengenkripsi data lama serta mengisi nik_hash.
-- Isi data tidak diubah oleh file ini, hanya ukuran kolomnya.

-- 1. NIK: indeks unik pindah ke nik_hash (sidik NIK), karena hasil enkripsi selalu berbeda.
ALTER TABLE hris_karyawan DROP INDEX hris_karyawan_nik_unique;
ALTER TABLE hris_karyawan
  MODIFY nik TEXT NULL,
  ADD COLUMN nik_hash CHAR(64) NULL AFTER nik,
  ADD UNIQUE INDEX hris_karyawan_nik_hash_unique (nik_hash),
  MODIFY alamat TEXT NULL;

-- 2. Alamat KTP: HANYA jika kolom alamat_ktp sudah ada
--    (dibuat oleh kolom-data-pribadi-hris.sql). Kalau belum ada, lewati baris ini.
ALTER TABLE hris_karyawan MODIFY alamat_ktp TEXT NULL;

-- 3. Rekening bank dan NPWP di struktur gaji.
ALTER TABLE hris_gaji_struktur
  MODIFY bank_no VARCHAR(512) NOT NULL DEFAULT '',
  MODIFY npwp VARCHAR(512) NOT NULL DEFAULT '';

-- 4. Cek: keempat baris harus menunjukkan tipe text / varchar(512).
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME = 'hris_karyawan' AND COLUMN_NAME IN ('nik', 'nik_hash', 'alamat', 'alamat_ktp'))
    OR (TABLE_NAME = 'hris_gaji_struktur' AND COLUMN_NAME IN ('bank_no', 'npwp')));
