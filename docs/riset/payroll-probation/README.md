# Riset Payroll & Probation — 30 Okt 2026

Riset 4 jalur paralel untuk menjawab keraguan: apakah sistem bisa setting
gaji probation ≠ gaji tetap + prorata otomatis di bulan transisi?

**Jawaban singkat: keraguan benar — sistem sekarang belum bisa.**
Satu karyawan hanya punya satu `pokok` + flag `probation` boolean
(efeknya hanya denda telat/alpa). Tidak ada gaji ganda, tidak ada
prorata transisi. Detail per jalur ada di file-file di bawah.

## Keputusan owner (30 Okt 2026, via tanya-jawab)

- **Basis prorata transisi: hari kerja** (konsisten dengan engine saat ini).
- **Cakupan gaji ganda: hanya pokok yang beda** (tunjangan sama).

## Isi folder ini

| File | Isi |
|---|---|
| `01-talenta-re-docs.md` | RE statis APK Talenta 2.124.2 + docs resmi Mekari (Prorate 4 mode, Update Payroll Component + effective date, Run Payroll ulang, Change Employee Status terpisah dari gaji) |
| `02-office-lama.md` | Office lama read-only: TIDAK punya payroll sama sekali (payroll di Talenta); probation = 1 field tanggal + item kalender; label warisan (`Probation selesai`, `Contract/Probation/Permanent`) |
| `03-api-saat-ini.md` | `laksamana-api`: 1 `pokok` + `probation` bool (`hris_gaji_struktur`); engine tidak baca `akhir_percobaan`; prorata hanya manual `prorata_hari` |
| `04-hris-saat-ini.md` | `laksamana-hris`: 1 field gaji + toggle status (hanya denda); tidak ada blend dua tarif; UI tidak kirim `baris[]` ke server |
| `laporan.html` | Laporan gabungan siap baca di browser (Bahasa Indonesia) |
| `README.md` | File ini — indeks + keputusan + rencana lanjut |

## Rancangan yang diusulkan (belum diimplementasi)

- Tambah `pokok_probation` + `pokok_tetap` (atau pakai ulang `pokok`) +
  `tanggal_efektif_tetap` default = `hris_karyawan.akhir_percobaan`.
- Rumus bulan transisi (hari kerja, hanya pokok beda):

  ```text
  pokok_terhitung = (hari_probation × pokok_probation
                   + hari_tetap     × pokok_tetap) / hariKerja_sebulan
  ```

  Contoh: probation 3,0jt, tetap 3,5jt, lulus tgl 11, hariKerja 22
  (7 + 15) → `(7×3,0 + 15×3,5)/22 = Rp3,34jt`, lalu × faktor kehadiran.

## Masih perlu diputus owner (§8 laporan.html)

1. Denda probation di bulan transisi: prorata juga atau full?
2. Lulus tepat di hari libur/cut-off: tanggal persis atau hari kerja berikut?
3. Perpanjangan probation setelah run dikunci: buka kunci + susun ulang, atau via rapel?
4. Pajak/TER/BPJS dari hasil blend atau tarif tetap? (usulan: blend)
5. Konfirmasi tunjangan tidak ikut split — sudah dipilih, tinggal final.

## Rencana implementasi (setelah lampu hijau)

1. `laksamana-api`: migrasi kolom gaji ganda + tanggal efektif →
   validasi → `HrisPayrollHitung` split dua tarif → baca `akhir_percobaan` →
   test `tests/Feature/Hris` → update `docs/api/hris.md`.
2. `laksamana-hris`: form 2 field gaji + datepicker tanggal lulus →
   preview split → kolom prorata di run → kirim `baris[]` yang kini tak dikirim.

## Sinkron ke device lain

Folder ini ada di dalam repo `laksamana-api` (git) supaya ikut terbawa.
Dari device ini jalankan `git add` + `commit` + `push`, lalu `pull` di device lain.
