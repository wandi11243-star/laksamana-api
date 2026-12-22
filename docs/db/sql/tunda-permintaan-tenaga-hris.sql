-- Tunda / lanjutkan permintaan tenaga (Des 2026).
-- Sama dengan migrasi 2026_12_21_100000_add_hris_permintaan_tunda,
-- untuk dijalankan manual di phpMyAdmin pada database CORE (deploy tidak menjalankan migrasi).
--
-- Aman dijalankan kapan saja: hanya menambah tiga kolom. Sebelum file ini dijalankan,
-- tombol Tunda di web menjawab "belum aktif" dan semua fitur lain tetap jalan.
-- Jalankan SATU KALI; menjalankan dua kali menghasilkan error "Duplicate column name".

ALTER TABLE hris_permintaan_tenaga
  ADD COLUMN ditunda_sejak BIGINT UNSIGNED NULL,
  ADD COLUMN ditunda_alasan VARCHAR(255) NOT NULL DEFAULT '',
  ADD COLUMN jeda_hari INT UNSIGNED NOT NULL DEFAULT 0;
