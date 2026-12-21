-- Level jabatan dan penanda "Mendesak" pada permintaan tenaga (Des 2026).
-- Sama dengan migrasi 2026_12_22_100000_add_hris_permintaan_level_mendesak,
-- untuk dijalankan manual di phpMyAdmin pada database CORE (deploy tidak menjalankan migrasi).
--
-- Aman dijalankan kapan saja: hanya menambah dua kolom. Sebelum file ini dijalankan,
-- permintaan tetap bisa dibuat; level dan Mendesak belum tersimpan dan target hari
-- memakai angka umum.
-- Jalankan SATU KALI; menjalankan dua kali menghasilkan error "Duplicate column name".

ALTER TABLE hris_permintaan_tenaga
  ADD COLUMN level VARCHAR(16) NULL,
  ADD COLUMN mendesak TINYINT(1) NOT NULL DEFAULT 0;
