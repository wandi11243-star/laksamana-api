# HRIS API (`/api/v1/hris`) — attendance (B1)

## Dasbor Tim

`GET /hris/kelola/dasbor/tim?divisi=<kode>&jenis=SEMUA|KARYAWAN|PEKERJA_HARIAN`
merangkum jumlah orang aktif hari ini, gender, lama kerja, job level, dan status
kerja. `jenis` bawaan `SEMUA`; `divisi` opsional. Hanya HR dan superadmin yang
dapat membaca. Respons berisi hitungan tanpa nama atau nomor telepon, daftar
divisi aktif, dan `peringatan` (array kosong jika DW tersedia). Divisi atau jenis
yang tidak dikenal menghasilkan `422 validation_failed`.

## Rekrutmen Fase 1

Permintaan Tenaga dan Lowongan dikelola lewat endpoint berikut. Kepala Divisi
hanya melihat permintaan di Divisinya; responsnya tidak menyertakan
`biaya_per_orang`. Respons permintaan dan lowongan menyertakan `divisi_nama`.
Permintaan juga menyertakan `lowongan_status` (`null`, `DRAF`, `BUKA`, atau
`TUTUP`). HR dan Penyetuju Rekrutmen dapat melihat biaya. `GET
/hris/lowongan` hanya untuk HR. Status `MENUNGGU_OWNER` lama dimigrasikan ke
`MENUNGGU_SETUJU`; nama kolom `owner_*` tetap dipakai di database, tetapi
respons mengembalikan `penyetuju_oleh`, `penyetuju_at`, dan `penyetuju_nota`.

| Method | Path | Akses dan perilaku |
|---|---|---|
| GET | `/hris/permintaan` | Kepala Divisi (Divisi sendiri, tanpa biaya), HR (semua, dengan biaya), atau Penyetuju (yang menunggu persetujuannya, dengan biaya) |
| GET | `/hris/permintaan/divisi` | `{id: kode, nama}` untuk Divisi aktif; Kepala Divisi hanya menerima Divisi yang dipimpinnya; HR dan Penyetuju Rekrutmen dapat membaca daftar |
| POST | `/hris/permintaan` | Kepala Divisi atau HR membuat permintaan; menerima `jenis_kerja` (`KARYAWAN`/`PEKERJA_HARIAN`), `level` (`CREW`/`STAFF`/`LEAD`/`MANAGER`) dan `mendesak` |
| PATCH | `/hris/permintaan/{id}` | HR mengubah permintaan belum final (permintaan `DISETUJUI` hanya `level` dan `mendesak`); pemohon mengubah permintaan berstatus `DIKEMBALIKAN`; wajib `berubah` |
| POST | `/hris/permintaan/{id}/decision` | `{status, nota?, jumlah_final?, alasan_ubah?, biaya_per_orang?, berubah}`. HR memeriksa `MENUNGGU_HR`; jika daftar penyetuju kosong, persetujuan membuat draf. Jika terisi, status menjadi `MENUNGGU_SETUJU`. Penyetuju atau superadmin memutus tahap itu |
| POST | `/hris/permintaan/{id}/kirim-ulang` | Pemohon atau HR mengirim ulang permintaan yang dikembalikan; wajib `berubah` |
| POST | `/hris/permintaan/{id}/tunda` | HR atau superadmin menghentikan jam proses HR pada permintaan `DISETUJUI` yang belum terpenuhi; `{alasan, berubah}`, `alasan` wajib (maks 255). Sudah ditunda: `409`; terpenuhi: `422`; kolom belum ada di database: `503 belum_siap`. Audit `permintaan_ditunda` |
| POST | `/hris/permintaan/{id}/lanjut` | HR atau superadmin melanjutkan; hari tunda ditambahkan ke `jeda_hari`; wajib `berubah`. Tidak sedang ditunda: `409`. Audit `permintaan_dilanjutkan` |
| GET | `/hris/rekrutmen/dasbor` | HR atau superadmin; angka dasbor rekrutmen tanpa biaya: `kartu` (`orang_dibutuhkan`, `kandidat_proses`, `buffer_siap`, `rata_proses_hr` dalam 6 bulan terakhir tanpa hari tunda, `perlu_ditindak`), `berjalan` (permintaan yang masih dicari, mendesak lebih dulu, dengan jumlah per tahap) dan `perlu_ditindak` (`PERMINTAAN_BARU`, `PROSES_LEWAT_TARGET`, `DRAF_BELUM_TERBIT`, `LAMARAN_LEWAT_BATAS`) |
| GET | `/hris/rekrutmen/buffer` | HR atau superadmin; kandidat yang layak dipanggil lagi per posisi. Masuk buffer bila tidak punya lamaran berjalan atau diterima, lamaran terakhirnya `DITOLAK` dengan alasan "Kuota sudah penuh" atau `MUNDUR`, dan tidak ada wawancara yang berakhir `TIDAK`. HR juga bisa memasukkan sendiri lewat `POST /hris/lamaran/{id}/tahap` dengan alasan "Disimpan ke buffer" (berlaku apa pun hasil wawancaranya). Tidak ada data baru yang disimpan; daftar dibaca dari riwayat lamaran. Urutan: `LANJUT` dulu, `MUNDUR` terakhir |
| POST | `/hris/rekrutmen/scan-cv` | HR atau superadmin; membaca satu CV tanpa menyimpannya. Body `cv` (base64), `cv_nama` (PDF, DOCX atau TXT), `lowongan_id` opsional. Hasil: `teks_terbaca` (false untuk foto, PDF pindaian, dan PDF terkunci, dengan `catatan`), `kontak` (nama, hp, email, domisili; tebakan, HR yang memastikan) dan `cocok` (`persen`, `ditemukan`, `belum`; pengecekan kata kunci kriteria lowongan terhadap teks CV, tanpa model AI dan tanpa layanan luar). Daftar lamaran (`GET /hris/lamaran`) memuat `cocok` (persen atau null) per kartu |
| GET | `/hris/rekrutmen/analisa-cv?sumber=&lowongan=&urut=&halaman=` | HR atau superadmin; isi halaman **Analisa CV**. Satu baris per orang, dari lamaran terbarunya yang punya CV. `sumber`: `CALON` (halaman **Daftar Calon Karyawan**: semua lamaran tahap `PRASELEKSI`, dengan atau tanpa CV), `BELUM` (bawaan; tahap Praseleksi, Baru atau Disaring, belum dianalisa), `BUFFER`, `SUDAH` (paling cocok dulu; `lowongan` mengurutkan untuk satu lowongan), atau `GUGUR` (lamaran tahap Baru atau Disaring yang CV-nya jelas gagal di syarat wajib lowongannya). Baris: `lamaran_id`, `kandidat_id`, `nama`, `posisi`, `tahap`, `sumber`, `dibuat`, `cv_terbaca`, `terdaftar[]` (semua lamaran orang itu), `analisa`. `meta`: halaman, `lowongan[]` yang dibuka (`kriteria: 0` tidak bisa dibandingkan), `maks_lowongan`, `gugur` (jumlah `GUGUR`), `ai` (`aktif`, `terpakai`, `batas`). `urut`: `TERBARU` (bawaan), `NILAI` (saring cepat tertinggi), `SKOR_BOT`. Untuk `CALON`, `lowongan` menampilkan pelamar lowongan itu, yang belum punya lowongan, dan isi Kumpulan CV. Lowongan berjudul "... Kumpulan CV" (`kumpulan: true`) hanya wadah: orangnya dibandingkan dengan semua lowongan yang dicari, dan perlu lowongan tujuan saat dimasukkan ke Pipeline. Tiap baris juga berisi `saring` (nilai saring cepat tanpa AI, maksimal 23, dengan `rincian[]` dan `syarat[]` beserta alasannya) dan `tanda[]` (`kode`, `alasan`) untuk "Perlu dicek". `kelompok` (khusus `CALON`) memilih satu tab: `COCOK` (termasuk yang belum melamar lowongan tertentu tapi pernah di posisi yang dicari dan nilainya 70% ke atas), `POTENSIAL` (pengalaman relevan, belum ada lowongan yang pas), `BELUM_PASTI`, `BELUM_COCOK`; tiap baris berisi `kelompok` dan `alasan_kelompok`, `meta.kelompok` berisi jumlahnya. Penilaian bot didahulukan dari nilai saring cepat. Kelompok hanya label, tidak memindahkan siapa pun |
| POST | `/hris/rekrutmen/analisa-cv/arsip` | HR atau superadmin. Body `lamaran_ids[]` (1 sampai 50). Tiap lamaran dicek ulang: masih `GUGUR` dan hasilnya tidak usang. Yang lolos cek menjadi `DITOLAK` dengan alasan `Tidak memenuhi syarat wajib` dan catatan berisi syarat serta kutipan CV; bisa dibatalkan lewat `lamaran/{id}/batalkan`. Hasil: `diarsipkan[]`, `dilewati` |
| POST | `/hris/rekrutmen/calon/arsip` | HR atau superadmin. Body `calon[]` (1 sampai 50: `lamaran_id`, `berubah`). Memindahkan calon ke arsip dengan alasan `Belum cocok`; bisa dibatalkan lewat `lamaran/{id}/batalkan`. Hasil: `dipindah[]`, `gagal[]` |
| POST | `/hris/rekrutmen/calon/pipeline` | HR atau superadmin. Body `calon[]` (1 sampai 50: `lamaran_id`, `berubah`), opsional `lowongan_id`. Memindahkan calon ke Pipeline tahap Baru; tanpa `lowongan_id` masuk ke lowongan yang dilamar. Hasil: `dipindah[]`, `gagal[]` (`lamaran_id`, `nama`, `alasan`) |
| POST | `/hris/rekrutmen/analisa-cv` | HR atau superadmin, hanya saat HR menekan tombol. Untuk CV yang belum disimpan. Body `cv` (base64), `cv_nama`, `nama` (dihapus dari teks), `lowongan_ids[]` (1 sampai 8, status `BUKA`, punya kriteria), `kandidat_setuju: true`. Teks CV tanpa identitas (`RedaksiPii::untukAi`) dan kriteria semua lowongan itu dikirim ke penyedia AI dalam satu panggilan. Hasil: `cocok[]` dari yang paling cocok (`lowongan_id`, `posisi`, `buka`, `kelompok` `POTENSIAL`/`PERLU_DICEK`/`KURANG_COCOK`/`TIDAK_SYARAT`, `skor`, `kriteria[]` berisi `teks`, `status`, `kutipan`, `wajib`; `usang` bila kriterianya berubah), `ringkasan`, `kekuatan[]`, `perlu_digali[]`, `pertanyaan[]`, `model`, `oleh`, `waktu`, `usang` (CV berubah). Berkas tidak disimpan; hasil ditahan 24 jam dan ikut tersimpan bila CV yang sama dicatat sebagai lamaran. Galat: `422 validation_failed`, `422 cv_tanpa_teks`, `422 kriteria_kosong`, `409 lowongan_tutup`, `409 sedang_dianalisa`, `429 ai_batas_bulan`, `503 ai_belum_dikonfigurasi`, `503 ai_gagal` |
| POST | `/hris/lamaran/{id}/analisa` | Sama, untuk CV yang sudah tersimpan. Body `lowongan_ids[]`, `kandidat_setuju: true`. Mengembalikan baris seperti `GET` di atas. Detail lamaran memuat `analisa` lengkap atau null; daftar lamaran memuat `analisa: {kelompok, skor}` untuk lowongannya sendiri atau null. Tidak pernah memindahkan tahap |
| GET | `/hris/lamaran/{id}/analisa/bahan?lowongan_ids[]=` | Hanya akun agen rekrutmen. Bahan untuk dianalisa agen dengan AI-nya sendiri: `lamaran_id`, `sidik`, `teks_cv` (tanpa identitas), `lowongan[]` (`lowongan_id`, `posisi`, `tugas`, `sidik`, `kriteria[]` berisi `no`, `teks`, `wajib`). Tanpa `lowongan_ids`: lowongan yang dilamar dulu, lalu lowongan lain yang sedang dicari dan punya kriteria, maksimal 8. `422 cv_tanpa_teks` bila CV berupa gambar |
| POST | `/hris/lamaran/{id}/analisa/hasil` | Hanya akun agen rekrutmen. Body `sidik` dan `lowongan[]` (`lowongan_id`, `sidik`, `kriteria[]` berisi `no`, `status` `TERPENUHI`/`SEBAGIAN`/`TIDAK_TERLIHAT`/`BERTENTANGAN`, `kutipan`, opsional `alasan` satu kalimat kenapa statusnya begitu, maksimal 300 huruf), opsional `model`, `ringkasan`, `kekuatan[]`, `perlu_digali[]`, `pertanyaan[]` (masing-masing maksimal 5). Semua kriteria wajib dijawab. Kutipan yang tidak ada persis di `teks_cv` dianggap `TIDAK_TERLIHAT`; `skor` dan `kelompok` dihitung server. `409 bahan_berubah` bila CV atau kriteria berubah sejak bahan diambil. Mengembalikan baris seperti `GET rekrutmen/analisa-cv` |
| DELETE | `/hris/permintaan/{id}` | Pemohon atau HR membatalkan sebelum status final; wajib `berubah` |
| GET | `/hris/lowongan?tutup=1` | HR membaca semua lowongan termasuk draf dan yang ditutup. Tanpa parameter, hanya `BUKA` |
| POST | `/hris/lowongan` | HR membuka sendiri melalui Permintaan Tenaga yang sama dan aturan persetujuan yang sama |
| PATCH | `/hris/lowongan/{id}` | HR mengubah draf; wajib `berubah` |
| POST | `/hris/lowongan/{id}/duplikat` | Lowongan `DRAF` baru (`201`, bentuk `bentukLowongan`) dari lowongan berstatus apa pun. Menyalin `posisi`, `divisi`, `jenis_kerja`, `jumlah`, `biaya_per_orang`, `deskripsi`, `kriteria`, `syarat_wajib`, `tentang_peran`, `tanggung_jawab`, `kualifikasi_publik`, `waktu_kerja`, `usia_min`, `tampil`. **Tidak** menyalin `slug`, `kode_link`, `terbit_at`/`terbit_oleh`, `tutup_tgl`, dan `permintaan_id` (kolom itu unik dan boleh kosong; permintaan tetap milik sumber, jadi salinan `permintaan_id = null`). Audit `lowongan_diduplikat` `{sumber_id}`. Bukan HR: `403`; id tak dikenal: `404` |
| GET | `/hris/karir/ringkas` | `{lamaran_baru: int}`: lamaran `sumber = WEBSITE` tahap `PRASELEKSI` (semua status lowongan), untuk lencana angka di menu Rekrutmen |
| POST | `/hris/lowongan/{id}/terbit` | HR menerbitkan draf; posisi dan jumlah wajib terisi; wajib `berubah` |
| POST | `/hris/lowongan/{id}/tutup` | HR menutup lowongan; wajib `berubah`; `tolak_sisa: true` menolak semua lamaran aktif dengan alasan Kuota sudah penuh |

Persetujuan dan pembuatan draf berada dalam satu transaksi. Setiap perubahan
memeriksa `berubah`; versi usang menghasilkan `409`. Biaya per orang berlaku
per bulan untuk Karyawan dan per shift untuk Pekerja Harian. `rekrutmenPenyetuju`
berupa daftar id User pada `/hris/settings`; hanya Admin Modul HRIS yang dapat
mengubahnya. `me/today` memuat `bolehSetujuRekrutmen`; perhatian menautkan
permintaan yang menunggu HR/penyetuju dan lowongan draf.

## Kandidat dan Lamaran (Fase 2)

Semua endpoint di bawah hanya untuk HR dan superadmin. Kepala Divisi hanya
menerima `pemenuhan` pada Permintaan Tenaga. Daftar permintaan memuat label,
jumlah terisi, dan jumlah kebutuhan tanpa nama kandidat, tahap, atau biaya.
Lowongan memuat `hitung` per tahap dan `diterima`.

| Method | Path | Akses dan perilaku |
|---|---|---|
| POST | `/hris/lowongan/{id}/lamaran` | Catat kandidat lama (`kandidat_id`) atau baru (`nama`, `hp` wajib); `sumber` wajib; opsional `email`, `domisili`, `catatan`, `cv`, `cv_nama`, `pakai_cv_lama`, `tetap_baru` |
| GET | `/hris/lamaran` | Daftar dengan filter `lowongan`, `tahap`, `halaman`; `meta.ringkasan` berisi jumlah tahap dan pemenuhan |
| GET | `/hris/lamaran/{id}` | Detail lamaran, kandidat, lamaran lain, dan riwayat |
| PATCH | `/hris/lamaran/{id}` | Ubah `catatan`, ganti CV (`cv`, `cv_nama`) atau hapus dengan `hapus_cv`; wajib `berubah` |
| POST | `/hris/lamaran/{id}/tahap` | `{tahap, berubah, alasan?, catatan?, lewat_kuota?, lowongan_id?}`. Dari `PRASELEKSI` hanya `BARU` (masuk Pipeline; `lowongan_id` boleh memindahkan ke lowongan aktif lain) atau `DITOLAK` (menjadi `ARSIP`). Setelah itu tahap hanya bisa maju, kecuali `DISARING` boleh kembali ke `BARU` |
| POST | `/hris/lamaran/{id}/batalkan` | Batalkan keputusan akhir; `{alasan, berubah}` |
| GET | `/hris/lamaran/{id}/cv` | Unduh CV privat dengan `Cache-Control: no-store` |
| GET | `/hris/kandidat/cari?q=` | Saran nama (awalan kata) atau nomor persis; maks. 8, HP tersamar |
| GET | `/hris/kandidat` | Arsip; filter `q`, `posisi`, `jenis_kerja`, `hasil`, `sumber`, `tag`, `dari`, `sampai`, `halaman`; `arsip=1` hanya orang yang semua lamarannya sudah selesai tanpa diterima |
| GET | `/hris/kandidat/{id}` | Detail kandidat dan semua lamaran |
| PATCH | `/hris/kandidat/{id}` | Ubah `nama`, `hp`, `email`, `domisili`, `tag`, `catatan`; wajib `berubah` |
| DELETE | `/hris/kandidat/{id}` | Hapus kandidat, CV, lamaran, dan riwayat; `{alasan, berubah}` wajib |

Tahap dapat maju langsung ke tahap yang lebih tinggi, tetapi tidak boleh
mundur. Keputusan akhir (Diterima, Ditolak, Mundur) hanya dapat diperbaiki lewat
**Batalkan keputusan** dengan alasan; sistem mengembalikan ke tahap sebelumnya
dan mencatat riwayat serta audit. `Mundur` berarti kandidat membatalkan sendiri.

Nomor HP wajib, dinormalisasi, dan boleh dipakai bersama. Jika sudah tercatat,
API memberi `409 hp_sudah_ada`; `tetap_baru: true` mengizinkan kandidat baru.
Lamaran ganda pada lowongan yang sama memberi `409 lamaran_sudah_ada`. Lowongan
Tutup memberi `409 lowongan_tutup`. Diterima saat kuota penuh memberi `409
kuota_penuh`; `lewat_kuota: true` mengizinkan keputusan setelah peringatan dan
dicatat di audit. Versi `berubah` yang usang memberi `409 version_conflict`.
Validasi memberi `422`, akses selain HR/superadmin `403`, dan id tidak ditemukan
`404`.

`POST /hris/lowongan/{id}/lamaran` menerima `ke_daftar_calon: true`: lamaran disimpan tahap `PRASELEKSI`, tidak muncul di Pipeline sampai HR memasukkannya.

**Lowongan yang sedang dicari** untuk analisa CV dan masuk Pipeline: status `BUKA`, atau `DRAF` dari Permintaan Tenaga yang sudah disetujui.
Website karir tetap hanya menampilkan `BUKA`. Draf hasil duplikat (tanpa permintaan) belum ikut sampai diterbitkan.

**Akun agen rekrutmen (bot).** `php artisan hris:akun-agen "Nama" --username=…` membuat akun baru dan mencatatnya di setelan
`agenRekrutmen` (hanya Admin Modul HRIS yang boleh mengubahnya). Login akun itu lewat `POST /auth/login` memberi token terbatas
`hris:agen-rekrutmen` yang menjangkau semua rute rekrutmen di dokumen ini (`permintaan`, `lowongan`, `rekrutmen`, `lamaran`,
`wawancara`, `penawaran`, `kandidat`, `hris/karir`) dengan hak HR, ditambah `GET /me`, `POST /auth/logout`, `GET /hris/me/today`,
`GET /hris/settings`, dan `GET /hris/kelola/struktur`. `lamaran/{id}/konversi` tetap tertutup karena membuat akun karyawan dan
struktur gaji. `POST lamaran/{id}/analisa` dan `POST rekrutmen/analisa-cv` juga tertutup karena memakai AI berbayar kita;
agen membaca CV dengan AI-nya sendiri lewat `analisa/bahan` dan `analisa/hasil`. Rute lain memberi `403 agen_tidak_berhak`. Dikeluarkan dari
setelan, akun itu langsung kehilangan haknya.

`POST /hris/rekrutmen/calon` (HR atau superadmin) memakai isian yang sama tanpa lowongan: CV disimpan di daftar calon
(`PRASELEKSI`, `lowongan_id` dan `posisi` `null`) untuk dibandingkan dengan lowongan yang dibuka kemudian. Satu orang
hanya punya satu baris menunggu seperti ini (`409 lamaran_sudah_ada`). Ke Pipeline lewat `lamaran/{id}/tahap`
dengan `tahap: BARU` dan `lowongan_id`, yang mengisi lowongannya.

CV lamaran lama disalin otomatis ke lamaran baru kandidat yang sama. Setelan
`rekrutmenRetensiBulan` bawaan 12 menghitung sejak aktivitas terakhir; kandidat
aktif tidak dihapus. `hris:harian` menghapus kandidat kedaluwarsa beserta berkas,
lamaran, dan riwayat. Admin Modul HRIS mengatur retensi, `rekrutmenAlasanTolak`,
dan `rekrutmenTag` melalui `/hris/settings`.

### Batas hari dan lama proses

Hari dihitung per tanggal kalender WIB. `rekrutmenBatasHari` (`BARU`, `DISARING`,
`INTERVIEW`, `DITAWARI`; bawaan 1, 2, 4, 3, rentang 1 sampai 60) adalah batas hari
kandidat di tiap tahap. `rekrutmenTargetLevel` (`CREW` 14, `STAFF` 21, `LEAD` 30,
`MANAGER` 45; rentang 1 sampai 365) adalah target proses HR per level jabatan
permintaan. `rekrutmenTargetHari` (bawaan 21) dipakai untuk permintaan yang belum
punya level. Ketiganya hanya bisa diubah Admin Modul HRIS.

`GET /hris/lamaran` dan `GET /hris/lamaran/{id}` menambah `hari_di_tahap`,
`batas_hari`, dan `status_sla` (`ok`, `batas`, `lewat`). Lamaran di tahap akhir
(`DITERIMA`, `MUNDUR`) mengembalikan ketiganya `null`. Hari di tahap dihitung dari
riwayat tahap terbaru, atau tanggal dibuat bila riwayat kosong.

Respons permintaan menambah `ditunda`, `ditunda_sejak`, `ditunda_alasan`,
`jeda_hari`, dan `lama` (`null` untuk `DITOLAK` dan `DIBATALKAN`). `lama` berisi
`menunggu_persetujuan`, `proses_hr`, `menunggu_mulai`, `total`, `target`, `lewat`,
`sisa`, dan `selesai`. `proses_hr` berjalan dari persetujuan sampai penerimaan
terakhir yang dibutuhkan, dikurangi hari tunda. Skema perlu
`docs/db/sql/tunda-permintaan-tenaga-hris.sql`; sebelum dijalankan, permintaan
terbaca sebagai tidak ditunda.

Talenta replacement, greenfield module on `core` (no legacy backend, no
parity). Why it is a v1 module and not v2: [ADR-0009](../adr/0009-hris-greenfield-module-reading-v1.md).
Decisions: [docs/modules/hris.md](../modules/hris.md) (Attendance A1–A9).
Code: `app/Modules/Hris`.

- Envelope: `{data, meta?}` / `{error:{code,message,details?}}`.
- Auth: `Authorization: Bearer <token>` (existing `POST /api/v1/auth/login`
  with name + PIN) + module `hris`. No device binding, no app biometric lock (A9).
- Lingkup (CONTEXT.md) is enforced on the server; the subject is always the
  token holder: `sendiri` (crew: own rows), `divisi` (Kepala Divisi: their
  divisions, never their own queue decision), `semua` (HR: module admins of
  `hris` plus the `hr` id list in settings; HR may decide their own queued
  punch, owner decision 2026-10-17).
- `/kelola` is an HRIS-admin surface in the PWA. `me/today.bolehKelola` is
  true only for `hris` module admins and superadmins. HR settings membership
  and division-head status do not grant entry to `/kelola`.
- `me/today.bolehFinance` is true for the ids in the HRIS `finance` settings
  list. Those users see only payroll Run, Laporan and slips in `/kelola`; the
  screens call the HR-or-Finance reads and never the HR write endpoints.
- `me/today.bolehAturKomponen` is true only for `hris` module admins (and superadmins).
  Only they may modify `komponenGaji` in payroll settings, as well as the `hr` and `finance`
  lists in attendance settings. Other HR staff receive 403 forbidden.
- Time: server time rendered as WIB. Money: n/a in B1.
- No liveness (A4). Defences are face match, the duplicate check, GPS and the
  audit photo.

## Rekrutmen Fase 3: jadwal wawancara

Semua endpoint ini hanya untuk HR dan superadmin. `GET /hris/lamaran` menambah
`jadwal_berikut` (`{id, mulai_at, jenis, status}` untuk jadwal TERJADWAL paling
awal, atau `null`), `konversi` (status kolom), dan `aksi` (kode tombol berikutnya).
Detail lamaran menambah `wawancara[]` (bentuk penuh, terbaru dulu), `aksi`, dan
`konversi: {status, user_id, onboarding_id, dw_pekerja_id}`.

| Method | Path | Body dan perilaku |
|---|---|---|
| GET | `/hris/rekrutmen/jadwal?rentang=hari_ini\|minggu_ini` | Jadwal terjadwal dalam rentang WIB; default `hari_ini` |
| POST | `/hris/lamaran/{id}/wawancara` | `{jenis: WAWANCARA\|COBA_KERJA, tanggal: YYYY-MM-DD, jam: HH:mm, lokasi, yang_dibawa?, pesan?, buka_wa?, berubah}`; simpan jadwal, maju ke INTERVIEW, balas pesan dan `wa_url` |
| POST | `/hris/lamaran/{id}/wawancara/pratinjau` | Isi sama tanpa `buka_wa`/`berubah`; hanya pratinjau pesan dan `wa_url`, tidak menulis |
| PATCH | `/hris/wawancara/{id}` | `{tanggal, jam, lokasi, yang_dibawa?, berubah}`; ubah jadwal dan siapkan pesan perubahan |
| POST | `/hris/wawancara/{id}/hasil` | `{datang, kriteria?: [{label, skor: 1..5 atau null}], catatan?, kesimpulan?: LANJUT\|PERTIMBANGKAN\|TIDAK, berubah}` |
| POST | `/hris/wawancara/{id}/batal` | `{catatan?, berubah}` |
| POST | `/hris/lamaran/{id}/penawaran` | `{posisi?, nominal?, rincian?, satuan: BULAN\|HARI\|SHIFT, tanggal_mulai: YYYY-MM-DD, catatan?, pesan?, buka_wa?, berubah}`; KARYAWAN memakai rincian bawaan bila tidak dikirim dan mengambil nominal dari komponen Gaji Pokok jika positif; PEKERJA_HARIAN wajib mengirim nominal dan menyimpan `nomor_surat`/`rincian` sebagai `null` |
| POST | `/hris/lamaran/{id}/penawaran/pratinjau` | Payload penawaran tanpa `buka_wa`/`berubah`; `rincian?` mengikuti aturan KARYAWAN; membalas `pesan` dan `wa_url` tanpa menyimpan |
| POST | `/hris/penawaran/{id}/jawaban` | `{jawaban: TERIMA\|TOLAK\|UBAH, catatan?, lewat_kuota?, berubah}`; TERIMA memeriksa kuota, TOLAK memindahkan lamaran ke MUNDUR, UBAH menutup versi ini agar HR dapat membuat versi baru |
| GET | `/hris/penawaran/{id}/surat` | Unduh surat penawaran PDF A4, `Cache-Control: no-store, private` |

Lamaran hanya boleh memiliki satu jadwal TERJADWAL; jadwal kedua menghasilkan
`409 jadwal_sudah_ada`. Kode `aksi`: BARU → `SARING`; DISARING → `PANGGIL`;
INTERVIEW dengan jadwal mendatang → `LIHAT_JADWAL`, jadwal lewat → `CATAT_HASIL`,
tanpa jadwal → `TAWARKAN`; DITAWARI → `CATAT_JAWABAN`; DITERIMA dengan konversi
`BELUM` → `JADIKAN_KARYAWAN` untuk KARYAWAN atau `MASUKKAN_POOL` untuk
PEKERJA_HARIAN; keadaan lain → `null`. Perhatian HR menambahkan
`wawancara_hari_ini` jika ada jadwal TERJADWAL hari ini WIB.

Detail lamaran memuat seluruh `penawaran` terbaru dahulu. Setiap item mencakup `id`, `lamaran_id`,
`versi`, `posisi`, `nomor_surat`, `rincian`, `nominal`, `satuan`, `tanggal_mulai`, `catatan`, `jawaban`, `jawaban_catatan`,
`jawaban_at`, dan `berubah`. Nomor surat KARYAWAN berurutan per tahun dan rincian menyimpan snapshot komponen Training/Kontrak. Semua HR boleh mengubah `rekrutmenSuratPenawaran` bersama setelan alur wawancara lewat `PUT /hris/settings`; setelan ini memvalidasi semua kunci, teks, daftar butir, komponen, dan masa Training/Kontrak. Buat dan jawab penawaran hanya untuk HR/superadmin; tanggal mulai
harus hari ini atau sesudahnya menurut WIB. Jawaban hanya dapat dicatat saat penawaran MENUNGGU.

Semua HR boleh mengubah `rekrutmenTemplatePesan`, `rekrutmenKriteriaNilai`, dan
`rekrutmenLokasiWawancara` lewat `PUT /hris/settings`; akses pengaturan ini tidak
dibatasi ke Admin Modul.

## Endpoints

| Method | Path | Lingkup | Notes |
|---|---|---|---|
| GET | `/hris/me/today` | all | Punch-screen bootstrap: shift today, MASUK/PULANG rows, nearest locations, server time, enrolment flag + face count (`wajahJumlah`), `perhatian[]`, and `bolehSetujuRekrutmen` |
| GET | `/hris/direktori` | all | Read-only active employee directory for crew: `[{id, nama, jabatan, divisi, noHp}]` sorted by `nama`. Missing `jabatan`, `divisi` or `noHp` is `null` (never synthesized); `noHp` is the only contact field crew can see, so colleagues can reach each other; exited/inactive employees and all other PII/contact fields (email, address, NIK, emergency contact) are excluded |
| POST | `/hris/punches` | self | Punch in/out. Repeated MASUK → `200 {duplikat:true}` (a DITOLAK MASUK is instead replaced in place and retried); repeated PULANG overwrites until HR decides it (then `409 sudah_diputus`). MASUK is `409 belum_pulang` while an earlier work date (within `koreksiMaksHari`) has a MASUK with no PULANG and no PULANG correction MENUNGGU/DISETUJUI; `details` = the `sisaKemarin` row. `201` otherwise. Optional `buktiWajah` (signed proof, replaces the client `descriptor`) |
| GET | `/hris/punches?from&to&user` | scoped | History. Crew are forced to their own rows; heads to their divisions |
| GET | `/hris/riwayat?bulan&user` | scoped | Monthly log for one user: daily rows + summary (Riwayat screen). `bulan` is `YYYY-MM`; `user` defaults to self |
| GET | `/hris/punches/{id}/photo` | scoped | Audit photo (self, HR, head of division) |
| GET | `/hris/queue` | HR + head | Queued punches, longest-waiting first (rows carry `nama` + `divisi`; no server filters — filter client-side) |
| POST | `/hris/punches/{id}/decision` | HR (own punch too) + head (division, not own) | `{status: VALID\|DITOLAK, nota?, berubah}` — the seen version; stale → `409 version_conflict`, decided → `409 already_decided` |
| POST | `/hris/faces/me` | self | Enrol own face: `{descriptors[1..3] | descriptor, model, foto, consent: true}` + optional `buktiWajah[1..3]` (one signed proof per descriptor; the straight photo binds the first). Active at once. Within the set, two descriptors farther apart than the threshold → `422 validation_failed`. Duplicate of another's → `409 wajah_milik_orang_lain` + HR audit |
| POST | `/hris/faces/me/tambah` | self | Complete own face (W3): `{descriptor, model}` + optional `buktiWajah` while AKTIF and below 3 descriptors → `{user_id, jumlah_descriptor}` + `wajah_dilengkapi` audit. Shares the cek rate limit. At 3 → `409 wajah_lengkap`; outside the threshold → `422 wajah_tidak_cocok`; someone else's → `409 wajah_milik_orang_lain` + HR audit; another model → `422` |
| POST | `/hris/faces/me/cek` | self | Pre-send check: `{descriptor[], model}` + optional `buktiWajah` → `{terdaftar, cocok}`. No score served. Every check audits `wajah_dicek` `{skor, cocok, model, sumber_wajah}` (no photo, no descriptor); 429 writes nothing. Shares the limit with `tambah`: 10 per 5 min per user → `429 terlalu_sering` |
| GET | `/hris/faces` | HR | Enrolled faces, **without** descriptors (`user_id`, `nama`, `model`, `consent_at`, `dibuat_oleh`, `ada_foto`, `jumlah_descriptor`, `gagal_cek_7h`, `version`). `gagal_cek_7h` counts `wajah_dicek` with `cocok: false` in the last 7 days |
| GET | `/hris/faces/kalibrasi` | HR | Check-score percentiles per model over the last 90 days of `wajah_dicek`: `{model: {n, p50, p90, p95, p99}}` |
| GET | `/hris/faces/{userId}/cek?limit=10` | HR | Recent `wajah_dicek` rows of one person, newest first (`[{waktu, skor, cocok, model}]`, limit ≤ 50) |
| GET | `/hris/faces/{userId}/photo` | HR | Enrolment photo stream |
| DELETE | `/hris/faces/{userId}` | HR | Reset: the person may enrol again |
| GET | `/hris/locations` | all | Attendance locations (read is open; the punch screen needs them) |
| GET | `/hris/pengguna` | HR + head | Roster id + name + division for HR pickers (heads: own divisions; crew: `403`) |
| POST | `/hris/locations` | HR | Create (radius clamped 30–2000 m). `201 {id}` |
| PATCH | `/hris/locations/{id}` | HR | Update (upsert body). `201 {id}` |
| DELETE | `/hris/locations/{id}` | HR | `{hapus: 1\|0}` |
| GET | `/hris/settings` | all | Merged settings map (defaults + stored rows) |
| PUT | `/hris/settings` | HR | `{data: {...}}` partial; unknown keys refused; modifying `hr`, `finance`, `cutiPencairanAktif`, `cutiBatasTerbawa`, or `rekrutmenPenyetuju` requires HRIS module admin access (`403` for non-admin HR) |
| POST | `/hris/admin/import-locations` | HR | One-time idempotent import of legacy absensi locations (by nama). `{dibuat, diperbarui}` |
| GET | `/hris/pengumuman` | all | Published announcements for the caller's active HRIS division(s), plus global notices. `?kelola=1` returns the caller's permitted authored items; HRIS admins see all. |
| GET | `/hris/pengumuman/{id}` | audience / author | Detail. An inaccessible or guessed id answers `404`, including foreign published notices. `?kelola=1` is required for an author's own draft. |
| POST | `/hris/pengumuman` | HR, head, granted writer, admin | Create a draft with `{judul, isi, semua, divisi_ids}`. Author id/name come from the session. A head is limited to the canonical HRIS division ids they lead, even if also granted extra rights. |
| PATCH | `/hris/pengumuman/{id}` | author / admin | Edit an owned draft or published item with `{judul, isi, semua, divisi_ids, berubah}`. The author and original `published_at` stay fixed; each successful edit increments `berubah` and `updated_at`. |
| POST | `/hris/pengumuman/{id}/publish` | author / admin | Publish a draft immediately with `{berubah}`. The server rechecks writer and audience scope, target divisions, and version under a row lock. |
| POST | `/hris/pengumuman/{id}/archive` | author / admin | Archive a permitted authored item with `{berubah}`. |
| GET | `/hris/pengumuman/options` | writer; admin for grant list | Returns audience choices. Admins also get active employee names, current announcement grants, and active divisions. |
| PUT | `/hris/pengumuman/grant` | HRIS module admin / superadmin | Set a selected active employee's announcement-only scope: `{user_id, semua_divisi, divisi_ids}`. This grant does not confer any HR endpoint privilege or `/kelola` access. |
| DELETE | `/hris/pengumuman/grant/{userId}` | HRIS module admin / superadmin | Revoke the selected employee's announcement-only grant. |

### Announcement access rules

Announcements and scoped grants are stored in `hris_pengumuman`,
`hris_pengumuman_divisi` and `hris_pengumuman_grant` on the `core` connection.
The feature has no attachment fields or storage. Public listing includes only
published rows. Drafts are visible to their author through the management
view and to admins. A writer's management list contains only their own items;
published content is available there only while every target remains in the
writer's current scope. Admins can manage all rows. Division heads are always
limited to divisions returned by `HrisDivisiService::petaKepala()`; an
additional grant never widens a head's publishing scope. HR settings members
can publish globally or to active divisions but still cannot open `/kelola`.
Other granted writers can publish globally or to the active divisions chosen
by an HRIS admin. All writes require `berubah`; a stale version answers `409`.

### Punch body

```json
{
  "arah": "MASUK",
  "lat": -6.2, "lng": 106.8, "akurasi": 12,
  "descriptor": [0.12, -0.03, "..."],
  "model": "sface-2021dec-int8",
  "buktiWajah": "<signed proof, replaces descriptor when valid>",
  "foto": "<base64, EXIF GPS stripped on device>",
  "alasan": "dinas luar (wajib bila di luar ketentuan)"
}
```

`lat`/`lng`/`akurasi`/`descriptor`/`model`/`foto`/`alasan`/`buktiWajah` are optional;
`arah` is required. A punch outside the rules without `alasan` is `422`.

### Signed face proof (`buktiWajah`)

The VPS signs the on-device embedding so a rooted phone cannot invent a
face: `token = base64url(payload JSON) + "." + base64url(HMAC-SHA256 over
the payload bytes)`. The payload keys run `v,kid,model,descriptor,
fotoSha256,iat` with no spaces. Verification (server time, never the phone)
checks the signature (`hash_equals`), a known `kid` (active or previous),
`model` equal to the request `model` field, age ≤ 120 s with 30 s future
skew tolerance, and — when a photo is sent — `fotoSha256` equal to the
SHA-256 of the decoded photo bytes. Any failure is `422
bukti_wajah_tidak_valid`. The signing keys live only in the server env
(`HRIS_FACE_SECRET` + `HRIS_FACE_KID`, rotation via `HRIS_FACE_SECRET_LAMA`
+ `HRIS_FACE_KID_LAMA`); with an empty secret every proof is refused and
`HRIS_FACE_BUKTI_WAJIB` counts as false.

Transition rules:

- A valid proof's descriptor **replaces** the client field on punch, enrol,
  cek and tambah. Enrol takes one proof per descriptor (`buktiWajah`
  length must equal the descriptor count); the straight enrolment photo
  binds the first proof.
- While `HRIS_FACE_BUKTI_WAJIB=true` (and a secret is set), requests without
  a proof are refused: punch ignores the client descriptor and queues
  (`WAJAH` when enrolled, `WAJAH_KOSONG` when not — still needs `alasan`
  like any queued punch); enrol/cek/tambah answer `422
  bukti_wajah_tidak_valid`.
- With the flag off, requests without a proof behave exactly as before.
- Face audits (`wajah_dicek`, `wajah_didaftarkan`, `wajah_dilengkapi`,
  `wajah_duplikat_ditolak`) carry `sumber_wajah`: `server` (descriptor from
  a verified proof), `klien` (descriptor from the client field), or `tanpa`
  (no descriptor was matched — unenrolled or wrong-model pre-check). Audit
  data never carries descriptor bytes.

### Punch item

```json
{
  "id": "01j…", "user_id": "u-dwipa", "nama": "Dwipa", "divisi": "bar",
  "tanggal_kerja": "2026-10-20",
  "arah": "MASUK", "waktu": 1760918400000, "jam": "09:00",
  "lat": -6.2, "lng": 106.8, "akurasi_m": 12,
  "lokasi_id": "01j…", "jarak_m": 42, "dalam_area": true,
  "shift_kode": "PAGI", "shift_mulai": "08:00", "shift_selesai": "17:00",
  "lintas_hari": false, "shift_sumber": "JADWAL", "dalam_shift": true,
  "telat_menit": 0, "pulang_awal": false, "kurang_menit": 0,
  "target_menit": 540, "durasi_menit": null, "curiga": [],
  "skor_wajah": 0.18, "wajah_ok": true,
  "status": "MENUNGGU", "alasan_antrean": ["LUAR_AREA"], "alasan_kru": "dinas luar",
  "diputus_oleh": "", "diputus_at": 0, "nota": "",
  "berubah": 1, "ada_foto": true, "foto_url": "/api/v1/hris/punches/01j…/photo"
}
```

- `dalam_area`: `jarak_m <= radius` **and** `1 <= akurasi <= akurasiMaks`
  (setting, default 100 m). Missing/zero/too-coarse accuracy is outside;
  no `jarak - akurasi` slack. No locations registered = inside (setup).
- `dalam_shift`: MASUK inside `[mulai - awalMenit, selesai]`; PULANG no later
  than the clock-out goal + `pulangLewatMenit`.
- `telat_menit` (MASUK): past `mulai +` the shift's own `toleransi`, or
  `toleransiTelat` when the shift has none, else 0. The tolerance used is kept in
  `info.toleransi_menit`, so changing it later never rewrites an old day.
- **Flexible shift** (`fleksibel_menit`, Office): a MASUK before the start or
  past the tolerance is VALID without approval for the hours, returns `fleksibel_menit`, and moves the goal to MASUK + that many
  minutes (`targetAsal: FLEKSIBEL`). A late MASUK, or one outside
  `[mulai - awalMenit, selesai]`, without `alasan` answers `422`; an early one
  inside that window needs none. `telat_menit` is
  0 while the hours are fulfilled; a PULANG before the goal brings the real
  lateness (`info.telat_jadwal`) back. Area and face rules still queue.
- `durasi_menit`
  (PULANG): minutes from the actual MASUK. `target_menit`: JADWAL snapshot
  duration, else `durasiKerja.orang[userId]`, else BAWAAN snapshot, else
  `durasiKerja.default`. The clock-out goal (2026-10-24) is the **scheduled
  end** of the MASUK snapshot for `ROSTER`/`SHIFT_BAWAAN` (arriving early
  never moves it; overnight ends the next day), and MASUK + target only for
  `PER_ORANG`/`CADANGAN`. `pulang_awal` + `kurang_menit`: PULANG before the
  goal (still VALID). Metrics live in `hris_ketukan.info`; rows predating
  the column recompute them live (`curiga: []`).
- `curiga[]`: suspicion flags, never a queue reason, HR/head readers only
  (crew get `[]`): `KOORDINAT_SAMA` (same point as the person's previous
  punch), `TITIK_PUSAT` (exactly on the location centre), `AKURASI_JANGGAL`
  (akurasi ≤ 1 or a multiple of 100), `KOORDINAT_KEMBAR` (another user sent
  the same point within ±5 min).

- Work date: a MASUK after midnight belongs to yesterday's overnight shift
  while that shift has not ended and has no MASUK yet; a PULANG is judged by
  the roster of its MASUK's work date (never the next day's cell).
- `shift_sumber`: `JADWAL` (roster cell), `BAWAAN` (default shift of a
  **nonshift** staff member; shift-Divisi crew with an empty cell are `NONE`),
  `NONE` (genuinely unscheduled), `TAK_TERBACA` (roster unreadable — recorded,
  never queued).
- `alasan_antrean`: `[]` when VALID, else one of `LUAR_AREA`, `WAJAH`
  (enrolled but mismatched — always wins over rostering reasons so a
  stranger's punch never hides behind a scheduling issue, and is decided
  before the roster-unreadable short-circuit), `TANPA_MASUK` (PULANG with no
  non-DITOLAK MASUK ≤ 18 h earlier), `TANPA_SHIFT`, `HARI_LIBUR`, `LUAR_SHIFT`
  (MASUK outside `[mulai - awalMenit, selesai]`; PULANG past
  `target + pulangLewatMenit`), `WAJAH_KOSONG` (never enrolled — always
  queues, an admin chore; the punch screen locks until Daftar Wajah).
  A `MENUNGGU` row always carries the crew's `alasan_kru`.
  `HARI_LIBUR` means the person's own schedule says off that day. A public
  holiday in the HRIS calendar never queues a punch; PH is earned only
  when both a VALID MASUK and a VALID PULANG exist for that work date (see
  the PH rules under B2).
- `berubah` is the ADR-0007 `version` column (the build prompt's `berubah`
  name maps to it; see the migration note). Send it back on decisions.
- A night-shift PULANG within 18 h of MASUK belongs to the MASUK date.

### Riwayat item

`GET /hris/riwayat?bulan=2026-10` answers one user's month, server-assembled
so the PWA needs no `jadwal` module grant for the log screen:

```json
{
  "bulan": "2026-10", "dari": "2026-10-01", "sampai": "2026-10-31",
  "hari": [{"tanggal": "2026-10-20", "jenis": "kerja",
    "masuk": {…}, "pulang": {…}, "tanpaMasuk": false,
    "kalender": null, "shift": {"kode": "PAGI", "mulai": "08:00", "selesai": "17:00",
    "lintas_hari": false, "sumber": "JADWAL", "libur": 0}}],
  "ringkasan": {"terlambat": 1, "pulang_awal": 0, "absen": 0, "tidak_clock_in": 0,
    "hadir": 20, "menunggu": 0, "terjadwal": 22},
  "rosterTakTerbaca": false,
  "lokasi": [{"id": "01j…", "nama": "Outlet", "lat": -6.2, "lng": 106.8, "radius": 120, "aktif": true}]
}
```

- `jenis` per day: `kerja` (a non-DITOLAK MASUK or PULANG exists),
  `libur-umum` (HRIS calendar, never queued), `libur-jadwal` (own roster
  flag), `cuti`/`izin`/`off` (roster cell code), `absen` (a real shift cell
  with no punch), `tanpa-jadwal` (no cell at all), `tak-diketahui` (roster
  unreadable, or today still in progress), `masa-depan`.
- Counting follows the meal rule (P2): only VALID punches count
  (`terlambat` from `telat_menit`, `pulang_awal` from the flag, `hadir`
  distinct days); MENUNGGU is reported but never counted; DITOLAK is
  ignored. Today never counts `absen` or `tidak_clock_in`.
- `masuk`/`pulang` are the punch item shape above (latest non-DITOLAK per
  direction). `shift` is the `shiftFor` answer (`JADWAL`, `BAWAAN`, `null`,
  never `false` — unreadable days set `rosterTakTerbaca` instead).
- `user` defaults to the token holder; heads and HR may pass `user` for
  someone in scope (outside it is `403`). Bad `bulan` is `422`.

### me/today item

```json
{
  "siapa": {"id": "u-dwipa", "nama": "Dwipa"},
  "tgl": "2026-10-20", "waktuServer": 1760918400000, "jam": "09:00",
  "shift": {"kode": "PAGI", "mulai": "08:00", "selesai": "17:00",
            "lintas_hari": false, "sumber": "JADWAL", "libur": 0},
  "masuk": {…}|null, "pulang": {…}|null,
  "wajahTerdaftar": true, "wajahJumlah": 2,
  "lokasi": [{"id": "01j…", "nama": "Outlet", "lat": -6.2, "lng": 106.8, "radius": 120, "aktif": true}],
  "aturan": {"akurasiMaks": 100, "awalMenit": 180, "pulangLewatMenit": 180, "toleransiTelat": 5},
  "targetMenit": 540, "targetAsal": "ROSTER", "bolehPulang": "17:00",
  "lingkup": "sendiri",
  "sisaKemarin": {"tanggal_kerja": "2026-10-19", "arah": "PULANG", "blok": 1, "masuk_jam": "22:04", "masuk_waktu": 1760898240000, "perlu_koreksi": true},
  "perhatian": [{"kode": "belum_masuk", "judul": "Belum absen masuk", "pesan": "Shift PAGI mulai 08:00.", "layar": "/absen", "tingkat": "penting"}]
}
```

`sisaKemarin` is the OLDEST unclosed MASUK of a past work date within
`koreksiMaksHari` days (no PULANG, and no PULANG correction MENUNGGU or
DISETUJUI for that date+block). While it is set, `POST /hris/punches` MASUK
answers `409 belum_pulang` (message "Kamu belum clock out untuk Sab, 14 Nov
2026 (masuk 22:04). Clock out dulu sebelum clock in.", `details` = this same
object minus `arah`). `perlu_koreksi` is false only while a normal PULANG now
still pairs to that MASUK (≤ 18 h and not past shift end + `pulangLewatMenit`);
otherwise the crew files Koreksi absen (arah PULANG, real time, reason) and
clock-in unlocks as soon as it is submitted. `null` when nothing is open. Every block of a
date counts: an open block 1 holds clock-in even when block 2 of that date is closed.

`shift` is `null` when unscheduled, `false` when the roster is unreadable.

`wajahJumlah` is the stored descriptor count (0 when not enrolled) so the
PWA can show "Lengkapi wajah" below 3.

`targetMenit` is the clock-out goal in minutes from the latest non-DITOLAK
MASUK (`null` without one); `targetAsal` identifies whether that goal came
from the roster snapshot (`ROSTER`), a per-person duration (`PER_ORANG`), the
default-shift snapshot (`SHIFT_BAWAAN`), flexible hours (`FLEKSIBEL`), or the
fallback duration (`CADANGAN`).
`bolehPulang` is `"HH:MM"` WIB of the clock-out goal: the scheduled end for
`ROSTER`/`SHIFT_BAWAAN`, MASUK + target otherwise (`null` without a MASUK).
`tgl` is yesterday while a night shift that started yesterday is still open.
`aturan.koreksiMaksHari` tells the correction form how far back it may go. `aturan` carries the punch-screen thresholds so the
PWA can warn before sending (missing fields on an old server = defaults).

The `kemarin_tanpa_absen` item links staff to a MASUK correction when
yesterday's scheduled shift has ended and there are no punches. It is
suppressed on days off, approved leave, locked dates, dates outside employment,
and when a correction is already pending or approved. It does not block
today's punches.

`perhatian[]` is computed on request (no push, no scheduler). Each item
carries `{kode, judul, pesan, layar, tingkat: 'info'|'penting'}`:

1. No MASUK X minutes after the shift starts (`perhatianTelatMenit`,
   default 15).
2. MASUK without PULANG X minutes after the shift ends
   (`perhatianPulangMenit`, default 60).
3. PH batches with a remaining balance whose expiry falls from today through 14 days ahead (the same window as `hangus_dekat` in `GET /hris/balances/me`).
4. Requests waiting for your approval (Kepala Divisi or HR only).
5. Your request or queue decisions from the last 3 days.
6. A near Akademi or onboarding deadline.
7. Alpa saat training (`alpa_training`, penting, HR only): warns when a PROBATION
   employee has alpa days in the current month. Mentions employee name, count,
   and that training SOP considers it failed (final decision remains with HR).

### Settings

Defaults (`PUT /hris/settings` takes a partial map; unknown keys are `422`; changing
`hr`, `finance`, `cutiPencairanAktif`, or `cutiBatasTerbawa` requires HRIS module admin access, otherwise `403`):

```json
{
  "awalMenit": 180, "toleransiTelat": 5,
  "akurasiMaks": 100, "pulangLewatMenit": 180,
  "durasiKerja": {"default": 540, "orang": {"u-dwipa": 480}},
  "tanpaShiftBoleh": false,
  "wajahAmbang": {
    "default": {"metric": "cosine", "ambang": 0.637},
    "sface-2021dec-int8": {"metric": "cosine", "ambang": 0.637}
  },
  "hr": ["u-admin"],
  "finance": ["u-finance"],
  "koreksiMaksHari": 7,
  "rosterHariMulai": 20,
  "jatahCuti": 12,
  "cutiBulananAktif": false,
  "cutiBulananMulai": "",
  "cutiHariPerBulan": 1,
  "cutiPencairanAktif": false,
  "cutiBatasTerbawa": null
}
```

`rosterHariMulai` (1–28) opens next month's roster on that day; the deadline is the last day of the current month.

`koreksiMaksHari` (1–31): how many days back crew may file an attendance
correction; older dates go to HR. A locked period (Uang Makan → Kunci) is
refused either way (`409 periode_terkunci`).

- `cutiBulananAktif` (boolean, default false): enables automatic monthly leave accrual on the 1st of each month for Kontrak and Tetap staff who have passed probation.
- `cutiBulananMulai` (`YYYY-MM`, default `""`): start month for accrual; required when `cutiBulananAktif` is true. Months prior to this are never backfilled.
- `cutiHariPerBulan` (1–3, default 1): leave days granted per month when active.
- `cutiPencairanAktif` (boolean, default false): enables proposed leave cash-out on January payroll runs. Only HRIS module admins may change this setting.
- `cutiBatasTerbawa` (0–365, default null): max carryover days when cash-out is active (required when `cutiPencairanAktif` is true; 0 means entire balance is proposed). Only HRIS module admins may change this setting.
- `absenDw` (`{"mulai": "" | "YYYY-MM-DD", "divisi": string[]}`, default `{"mulai":"","divisi":[]}`): the Pekerja Harian punching switch (#427 phase 2). Empty `mulai` = off: `POST /hris/punches` for a DW answers `403 absen_dw_belum_aktif`. From `mulai` (WIB) a DW may punch when the assignment's `divisi` is in `divisi` (case-insensitive; empty list = every divisi; the list limits scheduled punches and the ALFA job only: a DW with no assignment punches as a "dadakan" whatever the list says, see "DW dadakan"), and `hris:dw-kehadiran` starts counting. Invalid shapes are `422 validation_failed`. Only HRIS module admins may change it (`403 forbidden`), because it makes automatic ALFA (unpaid) possible.

- `awalMenit` (0–720): how early a MASUK is still VALID. `akhirMenit` is
  removed: PUT still accepts it and ignores it (old PWA sends it), and
  stored rows stay in the DB but no longer surface in reads.
- `akurasiMaks` (10–1000 m): GPS accuracy ceiling for `dalam_area`.
- `pulangLewatMenit` (0–720): grace past the duration target before PULANG
  queues `LUAR_SHIFT`.
- `durasiKerja`: minutes 60–1440 each; `orang` keys are User ids.
- The unenrolled always queue `WAJAH_KOSONG` (no setting). `wajahWajib` was
  removed: PUT still accepts it and ignores it (old PWA sends it).
- `wajahAmbang` defaults follow the OpenCV SFace reference (similarity ≥
  0.363 → distance ≤ 0.637, cosine); HR may still override per model, and
  stored values always win. The `/dev/kalibrasi` screen (W6) shows the
  `wajah_dicek` score percentiles next to the on-device different-person
  test to propose a threshold.
- `hr`: extra HR staff by User id; module admins of `hris` are always HR.
- `finance`: Finance staff by User id. They examine payroll drafts and open
  any slip, but never draft or edit salary structures. Being HR does
  not make someone Finance; only Finance gives the `finance` approval of a
  drafted run (HR gives `hr`, the owner gives `owner`; the third locks).
  An empty list makes a `finance` approval answer `422 finance_belum_ditunjuk`.

## Errors

| Status | `error.code` | When |
|---|---|---|
| 401 | `unauthenticated` | No/bad token |
| 403 | `module_not_granted` | Token without `hris` |
| 403 | `forbidden` | Outside Lingkup (foreign rows, crew in queue, non-HR writes) |
| 403 | `penyusun_tidak_boleh_setuju` | The person who drafted the last version approves as `finance` or `owner` (as `hr` is allowed) |
| 409 | `sidik_berubah` | Payroll approval bound to a `sidik` that no longer matches the stored draft (the lock's own `sidik_berubah` for inputs that drifted after approval is `422`) |
| 404 | `not_found` | Unknown punch/face/photo/request/attachment |
| 409 | `already_enrolled` | Enrol while AKTIF (needs HR reset first) |
| 409 | `wajah_lengkap` | Top-up at 3 descriptors (needs HR reset to replace the face) |
| 409 | `wajah_milik_orang_lain` | Face matches another enrolled person (audited for HR) |
| 422 | `wajah_tidak_cocok` | Top-up outside the threshold of the stored face |
| 422 | `bukti_wajah_tidak_valid` | Signed face proof missing (while mandatory), expired, or failing signature/kid/model/photo checks |
| 409 | `version_conflict` | Stale `berubah` (`details.current`) |
| 409 | `already_decided` | Deciding a non-MENUNGGU punch or a final request |
| 429 | `terlalu_sering` | Face pre-check over the rate limit (`details.retryAfter`) |
| 422 | `validation_failed` | Bad arah, missing alasan, bad descriptor/foto/settings/dates |
| 422 | `rejected` | Other rule rejections (legacy tone) |
| 422 | `saldo_kurang` | Request/adjustment exceeds the balance (`details.saldo/butuh`) |
| 422 | `semua_hari_libur` | A CUTI/PH whose dates are all scheduled days off or office holidays (nothing to charge) |
| 409 | `sudah_terkunci` | Locking an already-locked payroll run (`details.bulan`; normally `run_terkunci` first) |
| 409 | `run_terkunci` | Drafting/approving a locked payroll run, or rapel into a locked target month |
| 409 | `run_belum_terkunci` | Bank file, export or laporan before the third approval locks the month |
| 422 | `antrean_belum_kosong` | Locking payroll while overtime/claims await decision (`details.antrean`) |
| 422 | `belum_disetujui` | Lock attempted without all three approvals (internal guard) |
| 422 | `finance_belum_ditunjuk` | Approving while the Finance list in settings is empty |
| 422 | `sidik_berubah` | Locking after inputs changed post-approval (re-draft, then re-approve) |
| 422 | `plafon_terlampaui` | Claim over the monthly `plafonKlaim` (`details.terpakai/plafon`) |
| 422 | `jabatan_tidak_eligible` | Overtime filed from an ineligible role |
| 422 | `jadwal_tulis_ditolak` | Approved request whose Jadwal cells the approver may not write (HRD needs jadwal-admin rights or a heading Kepala Divisi) |
| 422 | `cuti_tak_bisa_manual` | Roster save stamping a leave code (`CUTI`/`IZIN`/`LAIN`) by hand — leave cells are born only from approved requests (`details` lists the offending cells) |
| 422 | `cuti_terkunci` | Roster save overwriting or deleting a leave-backed cell (a `CUTI`/`IZIN` cell, or an `OFF` cell with a `PH …` note, overlapping a DISETUJUI request) — cancel through the request flow instead |

## B2 — calendar, balances, requests

Leave, PH and requests (hris.md L1–L9). Tables: `hris_kalender`,
`hris_saldo_mutasi` (append-only ledger, saldo = SUM), `hris_pengajuan`.
Scheduler: `php artisan hris:harian` daily 01:10 Asia/Jakarta
(routes/console.php); the cPanel cron `* * * * * php artisan schedule:run`
drives it (docs/deploy.md).

| Method | Path | Lingkup | Notes |
|---|---|---|---|
| GET | `/hris/calendar?dari&sampai` | all | Holiday list; `jenis` is returned unchanged (web labels `CUTI_BERSAMA` as "Cuti bersama") |
| POST | `/hris/calendar` | HR | `{tanggal, nama, jenis?}` — `jenis` is `NASIONAL` (default), `PERUSAHAAN` or `CUTI_BERSAMA` (case/space variants such as `cuti bersama` are accepted); anything else is `422 Jenis libur harus NASIONAL, PERUSAHAAN, atau CUTI_BERSAMA.` Same date twice is `422`. `201 {id}` |
| DELETE | `/hris/calendar/{id}` | HR | `{hapus: 1}` |
| POST | `/hris/calendar/import` | HR | `{libur: [{tanggal, nama, jenis?}]}` or multipart `file` (.json/.csv). Upsert by date: `{dibuat, diperbarui}`. Same `jenis` rules; an unknown or blank `jenis` imports as `NASIONAL` |
| GET | `/hris/balances/me` | self | `{PH: {saldo, hangus_dekat}, CUTI: {saldo, jatah_tahunan}}` — `hangus_dekat` lists PH batches expiring within 14 days (same window as the `ph_hangus` perhatian item) |
| GET | `/hris/balances?user&semua` | scoped | Always a list (HR without a filter sees their own); rows carry `nama`. `semua=1` (HR only) returns every person of `GET /hris/pengguna`, same set and order, computed in a fixed number of queries; `user` wins over `semua`, and `semua` is ignored for non-HR (crew keep their own row, Kepala Divisi their divisions) |
| GET | `/hris/balances/mutations?user` | scoped | Ledger history newest-first (`id,tanggal,jenis,delta,sumber,catatan,kedaluwarsa`); crew see their own |
| POST | `/hris/balances/adjust` | HR | `{user, jenis, delta, catatan}` — reason required; negative beyond balance is `422 saldo_kurang` |
| POST | `/hris/balances/koreksi-kedaluwarsa` | HR | `{mutasi_id, kedaluwarsa?, catatan}` — PH earn rows only; a move that would reorder consumed FIFO history is `422` |
| POST | `/hris/balances/import` | HR | `{mutasi: [{user, jenis, jumlah, tanggal, kedaluwarsa?, catatan?, kunci?}]}` or multipart `file` (.json/.csv); `coba: true` dry-runs (validates + reports, writes nothing). Idempotent per `kunci`: `{dibuat, dilewati, galat, coba}` |
| GET | `/hris/requests?user&status&jenis&page?&per_page?` | scoped | Request list, newest first; rows carry the requester's `nama`. No paging params → bare list (max 500, legacy shape, no `meta`). With `page?`/`per_page?` (`page` ≥ 1, `per_page` 1–500, default `per_page` 500) → `{data, meta{total,page,per_page}}` |
| GET | `/hris/requests/preview?jenis&dari&sampai?` | self | Dry run of the filing below for the caller, so the crew form shows what the server will charge: `{hari, hari_saldo, tanggal_libur[], saldo, cukup}`. `jenis` CUTI/PH/IZIN, `sampai` defaults to `dari`, max 31 days. `saldo` is the current balance (`null` for IZIN); `cukup` is `false` when every day is off (`hari_saldo` 0) or the balance is short, and always `true` for IZIN. It runs the same calculation as filing, so the two cannot differ. Writes nothing; only input errors are `422` |
| POST | `/hris/requests` | self | `{jenis, izin_jenis_id?, dari, sampai?, alasan, lampiran?, lampiran_nama?, idempotency_key?}` — IZIN needs an active `izin_jenis_id`, and proof when that kind requires it; CUTI/PH need balance. `201` new, `200` replay of the same key + payload, `409` on key reuse with a different payload |
| GET | `/hris/requests/{id}` | scoped | One request |
| GET | `/hris/requests/{id}/lampiran` | scoped | Attachment download |
| DELETE | `/hris/requests/{id}` | scoped | Cancel with `?berubah=` (the seen version; absent = old behavior): requester while waiting; HR also after approval (refund + cell cleanup). Stale → `409 version_conflict` |
| POST | `/hris/requests/{id}/decision` | head/HRD | `{status: DISETUJUI\|DITOLAK, nota?, berubah?, tahap_id?}` — legacy 2-step (head `MENUNGGU` → `MENUNGGU_HRD`, then HRD) or the frozen policy snapshot when the request carries `tahapan` (`tahap_id` selects the step; omit it for the current step). `berubah` is the seen version (absent = old behavior); stale → `409 version_conflict`, decided → `409 already_decided`. DITOLAK needs `nota` (`422 validation_failed`) |
| GET | `/hris/izin-policy` | scoped | Leave policies visible to the caller `{data: [{id, divisi_id, jenis, nama, aktif, tahapan[]}]}`; `divisi_id: null` = global default |
| GET | `/hris/izin-policy/preview?divisi_id?&jenis&dari&sampai?` | scoped | Approval chain preview for a (division, kind, date range): `{jenis, hari, tahapan[{urutan, peran, aturan, min_hari}]}` — the same snapshot logic filing uses, read-only |
| PUT | `/hris/izin-policy` | HR admin | Replace the whole policy set `{policies: [{divisi_id?, jenis, nama?, aktif?, tahapan: [{peran, aturan?, min_hari?, orang_user_id?}]}]}`; in-flight requests keep their frozen snapshot |

Calendar `jenis` effects:

- `NASIONAL`, `PERUSAHAAN`: tanggal merah for everyone. Shift crew who work it
  earn +1 PH, lembur on it needs `dispensasi`, a holiday never queues a punch.
  Office staff (Divisi `jenis` = `kantor`) get the day off: not charged to a
  CUTI/PH balance, `LIBUR` in the rekap, `libur-umum` in Riwayat.
- `CUTI_BERSAMA` (government collective leave): the same day off for office
  staff only (no saldo charge, `LIBUR` in the rekap, `libur-umum` in Riwayat).
  For shift crew it is a normal working day: no PH for working it, lembur on it
  is ordinary lembur (no `dispensasi`), Riwayat shows `absen`/`kerja` as usual
  (the `kalender` field is `null` for them) and it is charged against a CUTI.
  `HrisCalendar::isHoliday()` is therefore `false` for these rows.

### Request item

```json
{
  "id": "01j…", "user_id": "u-dwipa", "jenis": "CUTI",
  "tgl_mulai": "2026-11-02", "tgl_selesai": "2026-11-04", "hari": 3,
  "hari_saldo": 3,
  "alasan": "Keluarga", "ada_lampiran": false,
  "status": "MENUNGGU_HRD",
  "tahapan": [
    {"id": "01j…", "urutan": 1, "peran": "KEPALA_DIVISI", "aturan": "SATU_CUKUP", "status": "DISETUJUI", "oleh_id": "u-arif", "nota": "ok", "diputus_at": 1760918400000},
    {"id": "01j…", "urutan": 2, "peran": "HR", "aturan": "SATU_CUKUP", "status": "MENUNGGU", "oleh_id": "", "nota": "", "diputus_at": 0}
  ],
  "diajukan_at": 1760918400000,
  "head_oleh": "Arif", "head_at": 1760918400000, "head_nota": "ok",
  "hrd_oleh": "", "hrd_at": 0, "hrd_nota": "",
  "berubah": 1
}
```

- `diajukan_at` is the filing time (`created_at`) in ms since epoch.
- `hari` is the calendar span; `hari_saldo` is the charged days (scheduled
  days off and office holidays excluded). Legacy rows carry `null` and are
  read as `hari`. A CUTI/PH whose charged days are 0 is rejected at filing
  with `422 semua_hari_libur`; approval recomputes it because the roster may
  have changed. IZIN skips the balance check but still records it.
  `GET /hris/requests/preview` returns the same numbers before filing.
- A PH request pays only the days it charged. Approval writes an `OFF` cell
  noted `PH 25 Des` on each charged day; a day inside the span that was not
  charged (the person's roster day off, or a calendar holiday for office
  divisions) keeps showing `LIBUR` in the recap and is not paid as PH. A
  CUTI behaves the same way.
- `tahapan` is the frozen policy snapshot for this request (empty for legacy
  rows filed before policies existed). Each step carries `urutan`, `peran`
  (`ATASAN_LANGSUNG`/`KEPALA_DIVISI`/`HR`/`FINANCE`/`ORANG_TERTENTU`),
  `aturan` (`SATU_CUKUP` = one decider suffices, `SEMUA_HARUS_SETUJU` = every
  decider must agree), `status`, and the decision trail
  (`oleh_id`/`nota`/`diputus_at`). Shape order matches the
  `HrisRequestTahap` component in `openapi.json`.
- Filing resolves the most specific active policy ((divisi × jenis) beats the
  global default) and freezes its applicable steps — steps whose `min_hari`
  exceeds the requested length never enter the snapshot. Changing the policy
  later never moves running requests.
- Filing deducts nothing; approval deducts FIFO (oldest PH expiry first)
- `GET /hris/requests` without `page`/`per_page` returns the legacy bare
  list (no `meta`); with either param it returns `{data,
  meta{total,page,per_page}}` ordered by `diajukan_at` desc, `id` desc.
  (`docs/api/openapi.json` has no per-path `parameters` section for this
  endpoint, so the params live here only.)
- Filing deducts nothing; approval deducts FIFO (oldest PH expiry first)
  and writes Jadwal cells (`CUTI`→`CUTI`, `IZIN`→`IZIN`, `PH`→`OFF` with a
  note such as `PH 25 Des`). Days off are left untouched, so a CUTI over a
  Sunday keeps the `OFF` cell and is charged for the working days only.
  Cancelling an approved request removes only cells that still carry the
  request's code. The old Jadwal screens keep working unchanged.
- The head step needs the Kepala Divisi of the requester's division (never
  for their own request). A division with no head — or office staff outside
  every division — is head-approved by HR instead (two decisions stay two).
  A request filed by a Kepala Divisi themself also goes to HR for the Kepala
  step (a wakil never decides the head they represent); lembur and klaim
  follow the same rule. HR sees these in the normal Kelola list.
- `POST /hris/requests/{id}/decision` on a request that is not `MENUNGGU` or
  `MENUNGGU_HRD` (already `DITOLAK`, `DIBATALKAN` or `DISETUJUI`) is
  `409 already_decided`, even when a policy step was left `MENUNGGU`.
- Approving needs Jadwal write rights: the cells are written with the
  approving head's authority. An HRD who is neither a jadwal admin nor
  acting on a headed division gets `422 jadwal_tulis_ditolak`.
- `MASUK` and `PULANG` both `VALID` on a holiday earn +1 PH (also when a queued punch turns
  VALID late: the decision grants it at once, and if that step fails it is logged and the
  decision stands). The daily job rescans punches by work date and by decision time within
  the last 8 days, so a punch decided long after its holiday is still picked up; it is
  idempotent per user + date. PH before 10 Nov 2026 followed the old rule (MASUK alone);
  `php artisan hris:audit-ph [--dari=] [--sampai=2026-11-09]` lists those rows read-only
  (no write option). Expiry is the holiday + 3 months, first-to-expire first. Every PH
  earn path defaults to date + 3 months: holiday work, `adjust`, and `balances/import`
  rows with a blank `kedaluwarsa`. CUTI never expires. `koreksi-kedaluwarsa` can still
  clear a PH expiry explicitly.
  PH is never paid out. Annual leave quota is the `jatahCuti` setting
  (default 12), granted manually by HR — TODO(mentor) for the per-contract
  rule.
- Approved CUTI from the old Jadwal panel is deducted once during the
  transition (idempotent); requests beyond the balance are skipped and
  reported for HR to top up.
- Expiry correction (`koreksi-kedaluwarsa`) moves no money — saldo stays the
  row sum — and a batch that already served usage keeps its FIFO rank; the
  rest is corrected with a delta `adjust` instead.

### Kebijakan izin per divisi (policy)

One policy per (division × kind: `CUTI`/`PH`/`IZIN`), each an ordered list of
steps. A step names *who* (`peran`), the *pass rule* (`aturan`), and an
optional `min_hari` gate (the step only applies when the requested length
reaches it). Roles resolve at filing time against the org map
(`HrisDivisiKepala`, HR/finance gates); a division without a head falls back
to HR, and a decider never clears their own request. The table in B2 lists
the three endpoints: HR admins write the whole set with one `PUT`
(full replace, validated in one transaction), everyone previews their own
chain with `GET …/preview` before filing. Requests filed while no policy
matches keep the legacy 2-step walk (`MENUNGGU` → `MENUNGGU_HRD`).

## B3 — meal allowance, discipline, team KPI, People Score

Payroll phase a (P1–P2), discipline (S4), team KPI (K1), People Score
(S1–S3, S5). Money is whole rupiah; fixed salary is NOT stored here.

| Method | Path | Lingkup | Notes |
|---|---|---|---|
| GET | `/hris/meal/tarifs` | HR | Rates per (divisi, grade), effective-from |
| POST | `/hris/meal/tarifs` | HR | `{divisi?, grade?, nominal, berlaku_dari}`. `201 {id}` |
| DELETE | `/hris/meal/tarifs/{id}` | HR | `{hapus: 1}` |
| GET | `/hris/meal/preview?bulan` | scoped | Live recap, nothing stored |
| POST | `/hris/meal/lock` | HR | `{bulan}` — refused on a non-empty queue (`422 antrean_belum_kosong`) or a locked month (`409 sudah_terkunci`) |
| GET | `/hris/meal?bulan` | scoped | Locked snapshot, or live recap while open |
| GET | `/hris/meal/export?bulan` | scoped | CSV download (`-draft` suffix while open; XLSX follows when PhpSpreadsheet is added) |
| GET | `/hris/pelanggaran?user&dari&sampai` | scoped | Violation list |
| POST | `/hris/pelanggaran` | HR | `{user, tanggal, jenis?, tingkat?, sp_ke?, keterangan?}`. `201` |
| POST | `/hris/pelanggaran/{id}/batal` | HR | Void (never hard-deleted) |
| GET | `/hris/kpi?divisi&bulan` | scoped | Division score 0–120 with per-item capaian (crew: own division) |
| POST | `/hris/kpi/templates` | head/HR | Template + items; behind `kpiInputAktif` (`403 fitur_nonaktif`) |
| POST | `/hris/kpi/realisasi` | head/HR | `{item_id, bulan, nilai}`; behind `kpiInputAktif` |
| GET | `/hris/skor?bulan&user` | scoped | Score list with the active formula |
| POST | `/hris/skor/hitung` | scoped | Compute `{bulan, user?}` (crew: own only); locked months are `409 terkunci` |
| POST | `/hris/skor/kunci` | HR | `{bulan}` — immutable after |
| GET | `/hris/skor/formula` | all | Active formula + version history |
| POST | `/hris/skor/formula` | HR | `{komponen: {key: bobot}, berlaku_dari}` — new version; `pelatihan` is ignored, remaining weights are normalized at calculation, and locked snapshots keep their stored values |
| POST | `/hris/penilaian` | head/HR | `{user, bulan, aspek: {name: 1..5}}` — never self |

### Payroll P4 — lembur & klaim (backend baru, phase b)

| Method | Path | Lingkup | Notes |
|---|---|---|---|
| GET | `/hris/izin-jenis?semua?` | kru, HR | Izin kinds `{id, nama, dibayar, batas_dibayar_hari, tanpa_kepala, bukti_rahasia, bukti_galeri, mundur_koreksi, wajib_bukti, aktif, urutan, berubah}`; `semua=1` adds retired kinds for HR |
| POST | `/hris/izin-jenis` | HR | `{nama, dibayar?, batas_dibayar_hari?, tanpa_kepala?, bukti_rahasia?, bukti_galeri?, mundur_koreksi?, wajib_bukti?, aktif?, urutan?}` |
| PUT | `/hris/izin-jenis/{id}` | HR | Same fields. Kinds are switched off, never deleted |

Per-kind rules (#347; the migration turns them on for **Sakit**):

- `batas_dibayar_hari` (null = no limit): when `dibayar`, only the first N izin days of this kind in a month are paid; the rest count as `izin_tak_dibayar` in the rekap. Frozen on the request at final approval as `izin_batas_dibayar_hari`.
- `tanpa_kepala`: the request goes straight to HR. A Kepala Divisi still sees it but gets `403` on `putuskan`.
- `bukti_rahasia`: only HR and the requester may open the proof. Other viewers get `ada_lampiran: false`, `lampiran_nama`/`lampiran_url: null`, and `403` on `/requests/{id}/lampiran`.
- `bukti_galeri`: a client hint that the proof may come from the gallery, not only the camera.
- `mundur_koreksi`: the request may start up to `koreksiMaksHari` days in the past (`422 terlalu_lama` beyond that). Kinds without it keep the old rule.
- On approval the roster cell note shows the kind name (e.g. "Sakit"); the code stays `IZIN`.
| GET | `/hris/payroll/pengaturan/kru` | kru | Figures for crew forms only: `tarifLemburJam`, `maksLemburJamHari`, `overtimeLeaveJam`, `overtimeLeaveBerlakuBulan`, `plafonKlaim` |
| GET | `/hris/lembur?bulan=` | HR, Kepala Divisi | One run month, newest first: HR sees everyone, a Kepala Divisi the divisions they head; anyone else `403`; `bulan` wajib |
| GET | `/hris/lembur/saya?bulan?` | kru | Own filings, newest first (max 200) |
| POST | `/hris/lembur` | kru | `{tanggal, mulai, selesai, alasan, pra_setuju: true, dispensasi?, idempotency_key?}`. `201`, replay `200`; caps/rates from `payroll/pengaturan`. A date on the HRIS calendar (`NASIONAL` or `PERUSAHAAN`; `CUTI_BERSAMA` is a normal day) is refused with `422 validation_failed` unless `dispensasi: true`. The flag is stored and returned as `dispensasi` in every lembur row, so the Kepala Divisi and HR see it when deciding; approving the filing is the dispensation. A replay with a different `dispensasi` is `409 idempotency_bentrok` |
| POST | `/hris/lembur/{id}/kepala` | Kepala Divisi | `{status: DISETUJUI\|DITOLAK, nota?}` — DISETUJUI forwards to `MENUNGGU_HR`; reject needs `nota` |
| POST | `/hris/lembur/{id}/hr` | HR | `{status: DISETUJUI\|DITOLAK, nota?}` — settles; deciding again is `409 already_decided` |
| GET | `/hris/klaim?bulan=` | HR, Kepala Divisi | Same scope as `GET /hris/lembur` |
| GET | `/hris/klaim/saya?bulan?` | kru | Own filings, newest first (max 200) |
| POST | `/hris/klaim` | kru | `{tanggal, kategori: BBM\|parkir\|ATK\|medis\|dinas, nominal, struk, struk_nama?, idempotency_key?}`. `struk` is the receipt photo in base64 (JPEG or PNG read from its bytes, max 10 MB) and mandatory server-side (missing or invalid → `422 validation_failed`); max 30 waiting claims with a photo per person; monthly `plafonKlaim` counts pending rows (`422 plafon_terlampaui`); cut-off maps the date to `bulan_run` |
| GET | `/hris/klaim/{id}/struk` | owner, HR, Kepala Divisi of that division | Receipt photo (binary, `Cache-Control: private, no-store`); a reader other than the owner is audited as `struk_klaim_dibuka`. `404 not_found` for a claim filed before photos were stored (`ada_struk: false`) |
| POST | `/hris/klaim/{id}/kepala` | Kepala Divisi | `{status: DISETUJUI\|DITOLAK, nota?}` — DISETUJUI forwards to `MENUNGGU_HR`; reject needs `nota` |
| POST | `/hris/klaim/{id}/hr` | HR | `{status: DISETUJUI\|DITOLAK, nota?}` — re-checks the plafon at settlement; deciding again is `409 already_decided` |

Kasbon/bonus: NOT built (tunda) — those paths do not exist and answer
`404` (SegeraHadir).

### Payroll P4 — struktur, run, slip & laporan (backend baru, phase c)

| Method | Path | Lingkup | Notes |
|---|---|---|---|
| GET | `/hris/payroll/pengaturan` | HR | Versioned settings (`versi` + engine knobs); stored rows win over defaults; includes `bolehAturKomponen: true` for HRIS module admins |
| PUT | `/hris/payroll/pengaturan` | HR | `{tarifLemburJam?, …, plafonKlaim?, pajakAktif?, bpjsAktif?, komponenGaji?, pergantianGaji?, …}` — every key optional, unknown keys are `422`; writes a new `versi`; modifying `komponenGaji` or `pergantianGaji` requires HRIS module admin access (`403` for non-admin HR; submitting `komponenGaji` identical to stored settings is accepted with the key stripped before saving). `pergantianGaji` is `prorata` (default) or `bulan_berikutnya`, anything else `422` |
| GET | `/hris/payroll/struktur?user_id` | HR | One salary structure (`pokok` + `tunjangan[]` + bank + `ptkp`); zeroed defaults when never set |
| GET | `/hris/payroll/struktur/semua` | HR | Everyone's structure as it stands this month |
| POST | `/hris/payroll/struktur/massal` | HR | `{baris[{user_id, pokok?, tunjangan?, bank_nama?, bank_no?}]}`, max 500, all or nothing. Keys left out keep their stored value |
| POST | `/hris/payroll/struktur/simulasi` | HR, Finance | Simulasi perhitungan gaji tanpa menulis apa pun termasuk audit: `{pokok, tunjangan[], hari_kerja, hadir, cuti, ph, izin_dibayar, izin_tak_dibayar, alpa, telat_kali?, user_id?, tarif_harian?, status?, ptkp?}`. `status` hanya menerima `probation` atau `tetap` (bawaan `tetap`, selain itu 422). `ptkp` opsional (bawaan `TK/0`). Bila `tarif_harian` kosong dan `user_id` ada, tarif memakai tarif divisi/grade/struktur orang itu. Tanpa keduanya, keluaran memberi `tarif_harian: null` dan `uang_makan: 0`. Simulasi menghitung satu paket saja: perubahan bertanggal di tengah bulan tidak dibagi di sini. |
| GET | `/hris/payroll/struktur/{user_id}/perubahan` | HR | The user's salary changes, newest month first |
| POST | `/hris/payroll/struktur/{user_id}/perubahan` | HR | `{berlaku_bulan, berlaku_tanggal?, pokok, tunjangan?, alasan?}`: pay from that month on, or from `berlaku_tanggal` (`YYYY-MM-DD`, must lie inside `berlaku_bulan`, else `422`); same month replaces, date included (left out means from the 1st). A locked run in that month or later is `409 run_terkunci`. Answers and lists carry `berlaku_tanggal` (`null` when the change pays from the 1st). See [Salary change inside a month](#salary-change-inside-a-month) |
| DELETE | `/hris/payroll/struktur/{user_id}/perubahan/{id}` | HR | Cancel a change; same lock rule |
| PUT | `/hris/payroll/struktur/{user_id}` | HR | `{pokok?, tunjangan?[{nama, nominal, kena_pajak?, kena_bpjs?, kode?, tarif_harian?}], bank_nama?, bank_no?, npwp?, ptkp?, probation?}` — max 20 allowance rows. Baris dengan komponen `aktif: false` tetap dibayar sampai barisnya dilepas. |
| GET | `/hris/payroll/struktur/saya` | kru | Own structure (ESS read-only) |
| GET | `/hris/payroll/run/{bulan}` | HR, Finance | Read-only. Locked month: frozen snapshot (`keluar_bulan_ini: []`, `pencairan_cuti: []`). Open month: live computation from stored inputs, `draf_berubah: true` when it no longer matches `sidik_draf`. No run yet: `status: BELUM`. Returns `masukan`, `keluar_bulan_ini`, and `pencairan_cuti` (January runs when `cutiPencairanAktif` is on: `[{user_id, nama, sisa_akhir_tahun, batas, hari_usulan, upah_harian, usulan, ditambahkan}]`, otherwise `[]`) |
| POST | `/hris/payroll/run/{bulan}/susun` | HR | `{hari_raya?, baris?[{user_id, hadir?, hari_kerja?, prorata_hari?, telat_kali?, alpa_hari?, masa_kerja_bulan?, thr_manual?, tambahan?[{nama, nominal, kompensasi_cuti_hari?}], potongan_lain?[{nama, nominal}]}]}` — drafts from structures + approved overtime/claims; locked months are `409 run_terkunci` | A key left out of the body keeps its stored value.
| POST | `/hris/payroll/run/{bulan}/setuju` | HR, Finance, owner | `{peran: "hr"\|"finance"\|"owner", sidik}` — one call approves ONE peran, bound to the `sidik_draf` the client saw. Three approvals, any order; the third **locks the run in the same transaction** (overtime/claim queue empty, inputs unchanged, prerequisites, snapshot, leave compensation, attendance period — all as the old lock). Body `peran` outside the set is `422`; the peran must be one the caller holds (`403 forbidden`); `finance`: empty Finance list `422 finance_belum_ditunjuk`; the drafter may approve as `hr` but gets `403 penyusun_tidak_boleh_setuju` for `finance`/`owner`; missing draft `404`; locked `409 run_terkunci`; `sidik` differing from the stored one `409 sidik_berubah` ("Draf sudah berubah. Muat ulang lalu tinjau lagi."). Approving a peran twice is a no-op (`200`, first approver kept). One person holding several roles calls once per peran. If the third approval's lock fails, the whole call rolls back (nothing stored, status unchanged) with the lock's error: `422 antrean_belum_kosong` / `prasyarat_kunci` / `sidik_berubah` (inputs drifted since approval) / `saldo_kurang`. Answer: the run header; after the locking approval also `baris` (count) and `total_thp` |
| POST | `/hris/payroll/run/{bulan}/kembalikan` | Finance, owner | `{catatan, peran?: "finance"\|"owner"}` — `catatan` required; returns the draft to HR: `status: DRAF`, **all** approvals cleared (hr, finance, owner), note stored in `catatan_finance` (the column name predates the owner; the audit row `draf_dikembalikan` records `peran`). `peran` is optional, must be one the caller holds, default finance else owner; HR who is neither is `403`; a locked month is `409 run_terkunci` |
| POST | `/hris/payroll/run/{bulan}/rapel` | HR | `{user_id, selisih, alasan?}` — signed correction (`selisih` ≠ 0) paid out in the next month; a locked target month is `409 run_terkunci` |
| GET | `/hris/payroll/run/{bulan}/bank` | HR, Finance | Transfer file CSV bytes (bukan JSON; `bank-{bulan}.csv`) from the frozen snapshot; unlocked months are `409 run_belum_terkunci` |
| GET | `/hris/payroll/run/{bulan}/export` | HR, Finance | Snapshot workbook XLSX bytes (bukan JSON; `payroll-{bulan}.xlsx`) from the frozen snapshot; appends one column per component present in the month after old columns |
| GET | `/hris/slip?bulan&user_id?` | scoped | Own frozen payslip, or `data: null` when the month has no locked row for the caller; HR and Finance may ask for another user, everyone else gets `403` |
| GET | `/hris/slip/pdf?bulan&user_id?` | scoped | Frozen payslip PDF bytes (`slip-gaji-{bulan}.pdf`); renders allowances from `komponen` if present, with separate single line for meal allowance from `uang_makan` and `hari_makan`. Legacy slips without `komponen` render from old columns. Missing slip is `404 not_found` |
| GET | `/hris/payroll/laporan?bulan&divisi?` | HR, Finance | Month report over the frozen snapshot (`baris[{user_id, nama, divisi, total}]`, `jumlah_orang`, employer-cost `total`); exact division filter, unmapped users under `—` |
| POST | `/hris/payroll/impor-talenta` | HR | Multipart `berkas` (Talenta "Salary Report" xlsx), `bulan?`, `simpan?`. Without `simpan=1` only a preview (`{bulan, periode_berkas, tersimpan: null\|impor\|sistem, jumlah_orang, total, baris[{user_id, nama, jabatan, divisi, total}]}`). Saving stores a locked run whose rows are `talenta-<Employee ID>`, linked to no user, and replaces an earlier import. Every row and the grand total must add up (422 `berkas_tidak_valid`); a month drafted in HRIS is 409 `run_sudah_ada`; 2027-01 and later is 422 `bulan_tidak_bisa_diimpor` |

Run header (`GET run/{bulan}`, `susun`, `setuju`, `kembalikan`): `bulan`, `status`
(`BELUM` no run, `DRAF` no approvals, `REVIEW` at least one, `TERKUNCI`),
`sidik_draf`, `disetujui_finance`, `disetujui_finance_oleh`, `catatan_finance`,
`kunci_oleh` (whoever gave the locking approval), plus
`persetujuan: {hr, finance, owner}` where each is `{oleh, at}` (`at` ISO 8601, or
`null` for a finance approval given before the parallel flow) or `null`, and
`peran_saya: string[]` — which of `hr`/`finance`/`owner` the caller holds AND may
still approve on this draft (`finance`/`owner` are left out for the drafter;
empty once locked). The standalone `POST run/{bulan}/kunci` is removed (`404`):
the third approval locks. A re-draft that changes `sidik_draf` voids all approvals
(audit `persetujuan_gugur`); every approval writes `draf_disetujui` (with `peran`),
the lock writes `run_dikunci`; no rupiah in audit. `sidik_draf` covers every row's
amounts plus its bank account (`bank_nama`, `bank_no`), `ptkp` and the per-allowance
`kena_pajak`/`kena_bpjs` flags, so changing a bank account after an approval voids it like any
number change (at the lock: `422 sidik_berubah`). Amounts are unaffected; only the hash value changed.

### Upah harian (weekly Pekerja Harian pay)

Pembayaran mingguan Pekerja Harian (DW module) per minggu, Senin sampai Minggu. Penanda transfer (`bayarLunas`) tersimpan di `dw_setting` (kunci `<senin>|<kunciTujuan>`) dan berbagi data dengan Panel DW di Office.

| Method | Path | Lingkup | Notes |
|---|---|---|---|
| GET | `/hris/upah-harian/{senin}` | HR atau DW-HRD | Ringkasan dan daftar tujuan transfer mingguan. Non-HR menghasilkan `403`. Tanggal bukan hari Senin menghasilkan `422 validation_failed` |
| POST | `/hris/upah-harian/{senin}/tandai` | DW-HRD | `{kunci, nyala}`. Menandai atau membatalkan status transfer. Hanya DW-HRD (`403` jika bukan DW-HRD). Kunci tidak dikenal menghasilkan `422 validation_failed` |
| GET | `/hris/upah-harian/{senin}/export` | HR atau DW-HRD | Unduhan berkas CSV (`upah-harian-<senin>.csv`, BOM UTF-8) dengan neutralisasi formula injection |

#### GET `/hris/upah-harian/{senin}`

`senin` wajib berupa tanggal valid dan jatuh pada hari Senin (`YYYY-MM-DD`), selain itu menghasilkan `422 validation_failed`.

```json
{
  "data": {
    "senin": "2026-11-09",
    "sampai": "2026-11-15",
    "boleh_tandai": true,
    "jam_dasar": 6,
    "tambahan_panjang": 20000,
    "tarif_kosong": ["Barista"],
    "ringkasan": {
      "orang": 5, "transfer": 4, "shift": 12, "total": 1460000,
      "sudah_transfer": 1, "sisa": 1100000, "alfa": 1, "belum_dikonfirmasi": 3
    },
    "tujuan": [
      {
        "kunci": "BANK|1234567890",
        "jenis": "BANK",
        "bank": "BCA",
        "nomor": "1234 5678 90",
        "atas_nama": "Budi",
        "lengkap": true,
        "total": 360000,
        "shift": 3,
        "lunas": { "at": 1762750000000, "oleh": "Rina HR" },
        "orang": [
          {
            "dw_id": "dw1", "nama": "Budi", "shift": 3, "jam": 21.0, "total": 360000,
            "alfa": 0, "belum": 1,
            "rincian": [
              { "id": "a1", "tgl": "2026-11-09", "m": "17:00", "s": "01:00", "divisi": "FNB",
                "posisi": "Waiter/Waitress", "jam": 8.0, "tarif": 100000, "tambahan": 20000,
                "upah": 120000, "hadir": "HADIR", "dibayar": true }
            ]
          }
        ]
      }
    ]
  }
}
```

#### POST `/hris/upah-harian/{senin}/tandai`

Body `{ "kunci": "BANK|1234567890", "nyala": true }`. Kunci harus merupakan salah satu tujuan transfer minggu tersebut dengan `total > 0`, selain itu menghasilkan `422 validation_failed`.

```json
{
  "data": {
    "kunci": "BANK|1234567890",
    "nyala": true,
    "lunas": { "at": 1762750000000, "oleh": "Rina HR" }
  }
}
```

#### GET `/hris/upah-harian/{senin}/export`

Unduhan berkas CSV (`text/csv; charset=UTF-8`, BOM UTF-8, filename `upah-harian-<senin>.csv`), satu baris per tujuan dengan `total > 0`: `No,Jenis,Bank,Nomor,Atas nama,Untuk,Shift,Jumlah,Status`.

### Slip item (contoh Rp 3jt)

```json
{
  "bulan": "2026-10", "user_id": "u-dwipa", "nama": "Dwipa",
  "bank_nama": "BCA", "bank_no": "1234567890",
  "pokok": 3000000, "tunjangan_jabatan": 500000,
  "transport_makan": 300000, "tunjangan_kehadiran": 200000,
  "komponen": [
    {"kode": "jabatan", "nama": "Tunjangan Jabatan", "nilai": 500000},
    {"kode": "transport", "nama": "Uang Transport", "nilai": 300000},
    {"kode": "kehadiran", "nama": "Uang Kehadiran", "nilai": 200000}
  ],
  "lembur_jam": 4, "lembur": 40000, "thr": 0, "rapel": 0,
  "tunjangan_pajak": 0, "klaim": 50000,
  "bruto_pajak": 4090000, "upah_bpjs": 3500000,
  "pph_ter": 0, "bpjs_karyawan": {"jht": 70000, "total": 70000},
  "bpjs_perusahaan": {"total": 140000},
  "denda_telat": 0, "denda_alpa": 0, "thp": 4020000,
  "hadir": 26, "hari_kerja": 26, "masa_kerja_bulan": 14,
  "versi_pengaturan": 3,
  "jabatan": "Barista", "divisi": "Bar"
}
```

- `slip` reads the frozen snapshot only — never a live preview. ESS shows
  exactly what the owner locked; HR and Finance may open anyone's row (payroll
  for someone who already left still needs a slip), other users asking for
  another id are `403`.
- `laporan.total` is the employer cost: take-home (`thp`, already carrying
  signed rapel) plus the company BPJS share, plus a bonus when the slip
  carries one. Opening either is audited with ids only, never nominals.
- `bank`/`export` columns follow the slip order
  (`bulan,user_id,nama,bank_nama,bank_no,pokok,…,potongan_lain,denda,bpjs_karyawan,thp`);
  `denda` is telat + alpa, so income minus `potongan_lain`, `denda` and
  `bpjs_karyawan` adds up to `thp` up to the rounding step. Multi-bank runs
  split per `bank_nama`.
- Attendance lines into `susun` are manual input (defaults 26/26); no
  punch auto-pull.

### Salary change inside a month

Training ends on the 21st, the contract starts on the 22nd: the package changes
mid-month. Setting `pergantianGaji` (HRIS module admin; default `prorata`) decides
how a change with a `berlaku_tanggal` after the 1st pays. A change without a date,
or dated the 1st, pays in full from `berlaku_bulan`, exactly as before; one change
per person per month stays (the unique key).

- `bulan_berikutnya`: the new package starts on the 1st of the month after
  `berlaku_bulan`. The month itself stays on the old package. `GET struktur` and the
  form that edits "the pay in force" follow the same rule.
- `prorata`: the month is split at `berlaku_tanggal` into an old segment (days before
  it) and a new one (that day on), from the per-date recap (`HrisRekapAbsensiService`):

```text
hari_dibayar_s = hadir_s + cuti_s + ph_s + izin_dibayar_s + akan_datang_s     (s = lama, baru)
pokok          = round( sum_s  pokok_s    x hari_dibayar_s / hari_kerja )
komponen k     = round( sum_s  nominal_k,s x max(0, hari_dibayar_s - hari_tidak_dibayar_k,s) / hari_kerja )
uang makan     = sum_s  hari_hadir_s x tarif_harian_s          (per-person rate of the package in force that day)
```

  `hari_kerja` is the month's own, as for everyone else, so a person whose package
  does not change gets the same figure; the two shares of a component are added
  before rounding. `hari_tidak_dibayar_k,s` follows `dibayar_saat` of the component.
  A component present in one package only is paid for that segment's days only.
  Example (October 2026, 27 scheduled days, change on the 22nd: 18 days old, 9 new):
  pokok 2.700.000 then 3.240.000 pays (2.700.000 x 18 + 3.240.000 x 9) / 27 = 2.880.000;
  TJ Kesehatan 270.000 then 540.000 pays (270.000 x 18 + 540.000 x 9) / 27 = 360.000.

#### Probation fines in the month of graduation

A PKWT/PKWTT contract recorded after probation also carries the new pay (`gaji_baru` on
`POST .../kontrak`, see Kontrak). The graduation date is read from dates, never from when the
run is built: the `mulai` of the first non-cancelled PKWT/PKWTT contract after a PROBATION one
(or the first contract after a probation that only the profile recorded, `akhir_percobaan` before
it) that falls in the run's month; with nothing recorded after the probation yet,
`akhir_percobaan` + 1 day when that falls in the month. In that month the person counts as
on probation for days before the graduation date only: `denda_telat` and `denda_alpa` use the late
and absent days of those dates from the per-date recap (the row's `telat_kali` / `alpa_hari` still show
the whole month). A count HR typed on the line wins. A run built before and after the contract is
recorded gives the same figures and `sidik_draf`. Months without a graduation date are unchanged. Tax and
BPJS follow the blended package like everyone with a split month. A graduation on an OFF day keeps that date.

Decisions for the parts the formula leaves open:

| Part | Rule |
|---|---|
| THR | One month of the package the month **ends** on (the new one), as a change dated the 1st already did. No blend. Under `bulan_berikutnya` it is the old package. For a leaver appearing in a THR-active run, THR is prorated by whole months worked in the 12 months before hari raya (months between max(tanggal_gabung, hari_raya - 12 months) and tanggal_keluar, clamped 0..12) unless overridden by `masa_kerja_bulan` or `thr_manual`. |
| PPh 21 | Gross is the sum of the taxable shares: each segment counts a component by the `kena_pajak` flag of its own package; the TER gross-up then runs once on the month, as always |
| BPJS | Wage = pokok + the BPJS-liable shares, flag by flag per package, same cap rules |
| Denda probation | Per event (telat, alpa), counted over the whole month: a flat fine does not depend on the package |
| Kompensasi cuti, rapel, lembur, klaim, bonus | Unchanged: they are not packaged components. Daily wage for leave payout (`keluar_bulan_ini`) reads the package of the month's end |
| Uang makan | `tarif_harian` of the package in force on the attended date. A rate read from the division/grade table keeps one value for the month (read on the 28th), as for everyone else |
| Joiner or leaver | Paid against their own `hari_kerja` like anyone. Someone not employed on any day of one side of the date is paid the other package for the whole month, without marker or warning |
| HR correction | `prorata_hari`, `hari_kerja`, or a `hadir` that moves the paid days cannot be split by date. Nothing is guessed: the whole month is paid on the **old** package (what `bulan_berikutnya` would do, so a rapel can catch up later), the line carries `pergantian_gaji_tertahan {tanggal, alasan, pesan}` and the draft lists it in `peringatan.pergantian_gaji[]`. Same when there is no per-date recap (`alasan: tanpa_rincian`). `alasan` is `prorata_hari`, `hari_kerja`, `hadir`, `tanpa_rincian` or `rincian_tidak_cocok`. It never blocks the lock. A `hadir` equal to the recap's own count does not count as a correction |

- Draft line, split month: `pergantian_gaji: {tanggal}`; `komponen` shows one line per
  component with both shares added. `sidik_draf` adds one element per such person
  (date, split or held, component values); people without a mid-month change keep
  the fingerprint they always had. Changing the date or either package voids an
  approved draft; so does switching `pergantianGaji` (new `versi`).
- Slip (frozen at lock): `pergantian_gaji: {tanggal}` only when the month was paid in
  two packages. The screen and the PDF print "Gaji berubah mulai 22 Oktober 2026". Kotor
  minus potongan still equals `thp`; locked slips never change.
- Meal preview and recap rows (`GET /hris/meal/preview`, lock) of a split person add `segmen: {lama, baru}` with
  `{hari, nominal, total}`; `nominal` is the new package's rate and `total` the sum.
- Simulation prices one package: it does not take `berlaku_tanggal`.

### Meal recap item

```json
{"user_id": "u-dwipa", "divisi": "bar", "grade": "", "hari_hadir": 20,
 "nominal": 25000, "total": 500000, "rincian": ["2026-09-01", "…"]}
```

- A day counts on MASUK VALID (late counts, holidays count, MENUNGGU only
  once decided). Sick/IZIN/CUTI/OFF/ALFA never punch, so they never count.
  DW are excluded by construction (Pihak, never Users).
- Rate resolution per person: exact (divisi, grade) → (divisi) → (grade) →
  global default, latest `berlaku_dari` at work.

### Score item

```json
{"user_id": "u-dwipa", "bulan": "2026-09", "formula_versi": 1,
 "komponen": {"kehadiran": {"bobot": 50, "skor": 100, "kelengkapan": 100, "detail": {"terjadwal": 4, "hadir": 4}}},
 "skor": 100, "kelengkapan": 100, "terkunci": false, "diranking": true}
```

- Components (one class each, same interface): Kehadiran (VALID days over
  roster cells), Ketepatan (on-time over punches with a shift snapshot),
  KPI tim (division achievement capped at 100), Pelatihan (Akademi materials
  done, all-time), Disiplin (100 − penalties), Penilaian atasan (1–5 avg ×20).
- Missing data scores 0 with 0 completeness; `kelengkapan < 60` is not
  ranked. Achievement per KPI item is clamped 0–120% (`NAIK`: nilai/target,
  `TURUN`: target/nilai) and averaged by weight.

## B4 — perhatian (replaces push reminders and geofence)

No push devices, no geofence events, no scheduler. `GET /hris/me/today`
returns `perhatian[]` (see above); the PWA renders it as a "Perlu perhatian"
box. The punch body carries no `mock` field: the client sends only `lat`,
`lng`, `akurasi`, and the server treats a missing location as-is.

## B5 — manpower requests and CV screening

Recruitment (hris.md R1–R5). Owner = superadmin. Applicants auto-delete
after 12 months (`hris:harian`); HR can delete manually.

| Method | Path | Notes |
|---|---|---|
| GET | `/hris/permintaan?divisi&status` | Heads: own divisions; HR/owner: all |
| POST | `/hris/permintaan` | `{divisi, posisi, jumlah?, jenis?, alasan?, dibutuhkan_tgl?, kualifikasi?}` (head/HR). `201` |
| POST | `/hris/permintaan/{id}/decision` | `{status, nota?}` — HR step, then Owner step; approval opens a vacancy |
| DELETE | `/hris/permintaan/{id}` | Cancel before final (requester/HR) |
| GET | `/hris/lowongan?tutup?` | Vacancies with applicant counts |
| POST | `/hris/lowongan/{id}/tutup` | HR closes |
| GET | `/hris/pelamar?lowongan&tahap` | HR, contacts withheld |
| POST | `/hris/pelamar` | `{lowongan_id, nama, cv (base64 PDF/DOCX/TXT), cv_nama?, kontak?}` — extracts, redacts, encrypts contact. `201` |
| GET | `/hris/pelamar/{id}` | HR, contact decrypted |
| POST | `/hris/pelamar/{id}/tahap` | `{tahap, catatan?}` — forward-only; `DITERIMA` hires a draft (nonaktif) User |
| POST | `/hris/pelamar/{id}/screen` | AI advice (`?async=1` queues on `database`, needs a worker) |
| GET | `/hris/pelamar/{id}/screening` | Result history (prompts withheld) |
| DELETE | `/hris/pelamar/{id}` | HR permanent delete (file + rows) |

- Screening (`503 ai_belum_dikonfigurasi` until `HRIS_AI_URL`/`HRIS_AI_KEY`
  are set): redacted text + vacancy criteria → `{skor 0–100, alasan,
  ringkasan}`. The score is advice; HR moves the stages. Every result is
  stored with provider, model and prompt version.

## B6 — coordination tickets and onboarding

| Method | Path | Notes |
|---|---|---|
| GET | `/hris/coordination?status&divisi` | Scoped (own division traffic + own tickets; heads their divisions; HR all) |
| POST | `/hris/coordination` | `{judul, keDivisi, prioritas?, tenggat?, proyek?, detail?}` — from your division, status `Diminta`. `201` |
| GET | `/hris/coordination/{id}` | One ticket with the BD version (`berubah`) |
| PATCH | `/hris/coordination/{id}` | `{pelaksana?, status?, berubah}` — target head assigns; assignee/head/HR advance `Diminta → Diproses → Review → Selesai` (forward only; stale `berubah` is `409` with the live record) |
| GET | `/hris/design-requests` | Marketing → Konten requests, read-only |
| GET | `/hris/design-requests/{id}` | One request, read-only (reference bytes withheld) |
| GET | `/hris/onboarding/templates` | HR division templates |
| POST | `/hris/onboarding/templates` | `{divisi, langkah: [{kunci, judul, tenggat_hari?}], program_akademi_id?}`. `201` |
| GET | `/hris/onboarding?user` | Scoped checklists with progress |
| POST | `/hris/onboarding/start` | `{user, mulai, divisi?}` — steps from the template (or the O1 fallback), deadlines from `mulai`, Akademi program linked. `201` |
| POST | `/hris/onboarding/{id}/langkah/{kunci}` | `{selesai, catatan?}` — self/HR; `eval-*` takes HR/head |

- Ticket rows live in BD (`coord-requests`) and are touched only through
  `BdRecords` — same lock, same `RowSync`, same version guard as the BD
  panel. The assignee stores the legacy User id (stable across renames).
- Onboarding learning stays in Akademi (linked program id + title/deadline
  read, never copied); program progress rows are deliberately not written
  (no invented conventions in Akademi's store). Overdue steps join the
  daily reminders.

## E — Karyawan, org chart, Divisi and Jabatan (ADR-0012)

Who may call:

- **Pengelola**: HR (HRIS admins plus the `hr` list) and Pengelola Roster (admins of `jadwal`, Tim HRD). They read everything, including personal data, and add or change Karyawan.
- **HR**: Divisi and Jabatan writes.
- **Kepala Divisi**: reads the Karyawan of the Divisi they head (shift heads in Jadwal, kantor heads in HRIS) without personal data, and their own org subtree. No writes.
- **Crew**: gets `403` on every route below.

| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | `/hris/kelola/karyawan` | `status=aktif\|keluar\|semua`, `divisi`, `q`, `saring=kontrak\|dokumen` | `aktif` (default) includes exits dated today or later. `saring=kontrak` keeps the Karyawan named by any contract perhatian item (`kontrak_segera_habis`, `kontrak_lewat`, `kontrak_data_kurang`, `pkwt_batas`); `saring=dokumen` those with an expiring document (HR only, else `403`). Every row also has `kontrak_sisa_hari` (days to the current contract end, `null` when none) |
| POST | `/hris/kelola/karyawan` | `nama`, `pin?` (4–8 digits, default 1111), `tim?`, `no_hp?`, `email?` + Karyawan fields | Creates the Office User through `AccountService`, then the record. Office errors (`name_taken`, `email_taken`, …) → `422` with that code |
| GET | `/hris/kelola/karyawan-calon` | — | Active Users without a record |
| GET | `/hris/kelola/jejak-akses` | `page?`, `per_page?` (max 100, default 50), `oleh?` (name) | Owner and HR only, else `403`. Who opened or downloaded personal data, newest first: `{waktu (ms), oleh, aksi, label, tentang (user id), tentang_nama, jumlah?, bulan?, ip, perangkat}` + `meta {page, per_page, total}`. Written by: the employee list and profile when the reader sees personal data (`daftar_karyawan`, `profil_karyawan`; one's own profile is not logged), salary structure reads (`struktur_gaji`, `struktur_gaji_semua`), and the bank file / payroll Excel downloads (`unduh_bank`, `unduh_gaji`). Rows live in `hris_audit` with `ref_tipe = data_pribadi` and never hold the personal values |
| GET | `/hris/kelola/karyawan/{userId}` | — | Detail + `riwayat[]` + `bawahan[]`. NIK, address and ID-card address are stored encrypted (see below); the API returns them as plain text |
| PATCH | `/hris/kelola/karyawan/{userId}` | Karyawan fields, `berubah`, `berlaku_dari?`, `catatan?` | Divisi/Jabatan/atasan/status changes write `riwayat`. Stale `berubah` → `409 conflict`. Once the Karyawan has non-cancelled contract rows, changing `status_kerja`, `akhir_kontrak` or `akhir_percobaan` → `422 kontrak_dikelola` ("Status kerja dan tanggal kontrak diubah lewat tab Kontrak."); a value equal to the stored one still passes |
| POST | `/hris/kelola/karyawan/{userId}/jadikan` | Karyawan fields | Existing User → Karyawan |
| POST | `/hris/kelola/karyawan/{userId}/keluar` | `tanggal`, `alasan` (RESIGN, KONTRAK_HABIS, PHK, LAINNYA), `catatan?` | `KONTRAK_HABIS` also sets the current contract's `keputusan` to `DIAKHIRI` (when undecided). `409 masih_punya_bawahan` (details.bawahan) or `409 masih_kepala_divisi`. A date ≤ today deactivates the User and deletes later roster cells at once; a later date is handled by `hris:harian` |
| DELETE | `/hris/kelola/karyawan/{userId}` | — | Admin Modul HRIS only. Deletes a former employee and their Office User. Slips, attendance, requests and the salary change history stay; the name moves to `hris_karyawan_arsip` and that user id is never given to a new account. The salary setup, face photos and personal documents (files included) are removed. An account deleted from the Office panel is archived by name the same way. `409 masih_aktif`, `masih_punya_bawahan`, `masih_kepala_divisi`, `belum_catat_keluar`, `gaji_belum_terkunci` (details.bulan: the month of the last working day, or a later one that still owes them pay, is not TERKUNCI; months before 2027-01 were paid outside HRIS and are not asked for) or `akun_gagal_dihapus`. Files are removed after the transaction commits |
| POST | `/hris/kelola/karyawan/{userId}/batal-keluar` | — | Only while the User is still active. Clears a `DIAKHIRI` set by `keluar` |
| GET | `/hris/kelola/struktur` | — | Nodes `{user_id, nama, jabatan, level_urutan, divisi_id, divisi, atasan_user_id, atasan_otomatis}`; a head gets their subtree |
| GET/POST | `/hris/kelola/divisi` | `nama`, `jenis` (shift/kantor), `urutan?` | `kode` is generated (slug) and never changes |
| PATCH/DELETE | `/hris/kelola/divisi/{id}` | `nama?`, `jenis?` (only when empty), `urutan?`, `aktif?`, `berubah?` | DELETE = soft delete, `409 divisi_berisi` while members or heads remain |
| PUT | `/hris/kelola/divisi/{id}/kepala` | `user_ids[]` | Shift Divisi → Jadwal `heads`; kantor → `hris_divisi_kepala`. Heads must be employed Karyawan |
| POST | `/hris/kelola/divisi/{id}/pindahkan` | `ke`, `berlaku_dari?` | Moves every member (one history row each) |
| GET | `/hris/kelola/jabatan` | — | `{level[], jabatan[]}` |
| POST/PATCH/DELETE | `/hris/kelola/jabatan[/{id}]` | `nama`, `level_id`, `divisi_id?`, `urutan?`, `aktif?` | DELETE refused (`409 jabatan_dipakai`) while used |
| POST/PATCH/DELETE | `/hris/kelola/jabatan-level[/{id}]` | `nama`, `urutan?`, `aktif?` | DELETE refused (`409 level_dipakai`) while a Jabatan uses it |
| POST | `/hris/pengingat-absen/jalankan` | — | No login: header `X-Push-Key` (= `PUSH_SEND_KEY`), else 401. Runs one round of clock-in/clock-out reminders and answers `{terkirim}`. The laksamana-push service calls it every minute; each reminder is sent once, so repeats are harmless |
| GET | `/hris/kelola/tim-otomatis` | — | HR. `{label:{jabatan_id:labels}, baris[]}`: per active Karyawan `tim_sekarang`, `tim_usulan` (shift Divisi name or `Office`, then the Jabatan labels; null without Divisi), `sama`, `dampak` (`akses_hilang/baru`, `tim_hilang/baru`, `stock_hilang/baru`, `jadwal`, `ada_yang_hilang`) |
| PUT | `/hris/kelola/tim-otomatis/label` | `label` `{jabatan_id: string\|null}` | HR. Replaces the labels sent (empty removes); stored in `hris_pengaturan` key `timJabatan`, no schema change |
| POST | `/hris/kelola/tim-otomatis/terapkan` | `user_ids[]`, `izinkan_hilang[]?` | HR. Writes the proposed Tim (Office `keterangan`) per User; a change that takes something away is skipped unless the User is in `izinkan_hilang`. `{hasil[]: {user_id,nama,status: diterapkan\|sama\|dilewati,pesan}}`. Afterwards a Divisi/Jabatan change in PATCH `/kelola/karyawan` moves the Tim along (`tim_berubah`) only when the Tim still equals the old proposal |

**Karyawan fields:** `divisi_id`, `jabatan_id`, `atasan_user_id` (empty means the Divisi's Kepala Divisi; self, cycles and non-employees are refused), `status_kerja` (PROBATION/KONTRAK/TETAP/MAGANG), `nik` (16 digits, unique), `jenis_kelamin` (L/P), `tanggal_lahir`, `alamat`, `kontak_darurat_nama`, `kontak_darurat_hp`, `tanggal_gabung`, `akhir_percobaan`, `akhir_kontrak`.

**Extra personal fields:** `tempat_lahir`, `agama` (ISLAM/KRISTEN/KATOLIK/HINDU/BUDDHA/KONGHUCU), `status_nikah` (BELUM_KAWIN/KAWIN/CERAI_HIDUP/CERAI_MATI), `golongan_darah` (A/B/AB/O), `alamat_ktp`, `bpjs_tk` and `bpjs_kes` (digits, 8–20). They are columns added by `2026_12_08_100000_add_profil_tambahan_to_hris_karyawan`, which the owner applies on each server by hand (docs/deploy.md "New core migrations"). Until then the keys are absent from Karyawan responses (a present key with `null` means empty) and a write carrying a value is refused with `422 profil_tambahan_belum_siap`; empty values are ignored. Deploying the code before the migration is safe.

**Karyawan item:** `user_id`, `nama`, `aktif` (Office login), `tim`, `divisi{id,kode,nama,jenis}|null`, `divisi_impor`, `jabatan{id,nama,level,level_urutan}|null`, `jabatan_impor`, `atasan_user_id`, `atasan{user_id,nama,otomatis}|null`, `status_kerja`, dates, `alasan_keluar`, `catatan_keluar`, `berubah`. For Pengelola it also carries `nik`, `jenis_kelamin`, `tanggal_lahir`, `alamat`, `kontak_darurat_*`, `no_hp`, `email` and, once the migration has run, the extra personal fields. Write responses add `peringatan[]` when the Jadwal placement or the Office HR columns could not be updated.

## P — crew profile and contact change requests with HR approval (issue #344)

Crew read their current profile from the server and propose contact
corrections; nothing official changes at submit. An Admin Modul HRIS
(superadmin `*` included) approves the whole patch or rejects it with a
readable note. The `hr` settings list, Kepala Divisi, Admin Jadwal and
announcement grantees get `403` on every route below.

Only these five fields can be requested: `email`, `no_hp` (both on the
Office User via `AccountRepository`), `alamat`, `kontak_darurat_nama`,
`kontak_darurat_hp` (on the Karyawan row). Anything else in `perubahan`
is a `422`; a diff that changes nothing is `tidak_ada_perubahan`.
`PUT /api/v1/me/contact` and the other Office apps keep their direct
behaviour on purpose: a contact changed elsewhere while a request waits
is detected as a `409 kontak_berubah` at approval, never silently
overwritten.

| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | `/hris/me/profile` | — | Current profile: `kontak{email,no_hp,alamat,kontak_darurat_nama,kontak_darurat_hp}`, `editable_fields`, `revisi_profil`, `pengajuan_aktif` |
| GET | `/hris/me/profile-change-requests` | `status?`, `page?`, `per_page?` | Own history, newest first |
| POST | `/hris/me/profile-change-requests` | `perubahan{...}`, `revisi_profil`, `idempotency_key` | `201` MENUNGGU, official contact untouched; same key + payload replays (`200`), same key + other payload is `409`; stale `revisi_profil` is `409 profil_berubah` |
| GET | `/hris/me/profile-change-requests/{id}` | — | Own detail with `beda[{field,lama,baru,terkini,konflik}]`; another person's id is `404` |
| POST | `/hris/me/profile-change-requests/{id}/cancel` | `berubah` | Only the owner and only MENUNGGU; `409` on a stale version |
| GET | `/hris/kelola/perubahan-profil` | `status`=MENUNGGU, `divisi?`, `q?`, `user?`, `page?`, `per_page?` | Oldest first with an accurate `meta.total` |
| GET | `/hris/kelola/perubahan-profil/{id}` | — | Detail plus `apply_account_ok`, `apply_core_ok`, `apply_galat`, `apply_percobaan` while DIPROSES |
| POST | `/hris/kelola/perubahan-profil/{id}/decision` | `status` DISETUJUI/DITOLAK, `catatan?` (required on reject), `berubah`, `idempotency_key?` | Whole patch only; replaying the final status returns it, a different one is `409` |

**Apply strategy (two storages, no shared transaction):** `core` holds the
request and the Karyawan row, the legacy account database holds
email/no_hp. On approval the service first checks the requester is still
an active employee, the email is still free and the requested fields
still match the snapshot — all inside a row lock, so a failed check
leaves MENUNGGU. It then persists DIPROSES, writes the Account fields
through `AccountRepository::updateUser` (requested keys only; never
`saveUserCore`/`applyContact`, so PIN/active/name never move), verifies
on read-back (a missing legacy email column fails visibly as
`email_tak_tersimpan` instead of a false success), writes the Karyawan
fields, verifies, and only then marks DISETUJUI. A crash in between
leaves a DIPROSES row with `apply_galat` naming the failed target only
(no PII in audit/logs); the same decision endpoint retries it,
skipping targets that already match. DIPROSES accepts only a DISETUJUI
retry; rejecting it is `409 sudah_diproses`.

**Release:** the `hris_perubahan_profil` migration is additive on `core`
(no legacy DDL). Ship the schema before the API, then the HRIS frontend.

**Side effects:**
- A write keeps the Jadwal Penempatan Divisi in line: a shift Divisi uses its kode, and anything else uses `nonshift`.
- A write mirrors Jabatan, status kerja (Talenta words), join date and the Divisi name into the Office User's HR columns.
- The env switch `HRIS_HANYA_KARYAWAN` (default `false`) limits HRIS Akses Bawaan to Users with a record (E10).

## J — master shift and block shifts (ADR-0012)

The shift definitions stay in the Jadwal setting (`shifts`), so the old panels keep working. HRIS adds three keys to a definition, and the old screens ignore them:

- `blok` `[{m,s},…]`: two or more blocks. `m`/`s` then span from the first start to the last end.
- `divisi` `[kode]`: shift Divisi only. When absent, the shift is for every Divisi.
- `aktif` `0`: hides the shift from new roster cells.

| Method | Path | Body | Notes |
|---|---|---|---|
| GET | `/hris/kelola/shift` | — | Any HRIS user. Item: `kode, nama, warna, mulai, selesai, blok[{mulai,selesai}], libur, divisi[], aktif, urutan, terkunci, toleransi, fleksibel_menit` (the last two may be `null`) |
| POST | `/hris/kelola/shift` | `nama`, `warna` (#RRGGBB), `blok[{mulai,selesai}]` (1–3, in order, only the last may pass midnight), `divisi[]?`, `libur?`, `toleransi?` (0–120 minutes, `null` = `toleransiTelat`), `fleksibel_menit?` (60–900, `null` = fixed hours, one block only) | HR. `kode` = the name in upper case without spaces (`Split Malam` → `SPLITMALAM`), suffixed on a clash |
| PATCH | `/hris/kelola/shift/{kode}` | same keys, plus `urutan?` and `aktif?` | HR. OFF/IZIN/CUTI/LAIN: only name, colour and order (`409 shift_terkunci`) |
| DELETE | `/hris/kelola/shift/{kode}` | — | HR. Refused for locked shifts and for any code a roster cell ever used (`409 shift_dipakai`: deactivate it instead) |

**Block punches (J4):**
- Every punch carries `blok` (1-based).
- A MASUK belongs to the block its time falls in; the boundary is the middle of the gap.
- A PULANG belongs to the block of the open MASUK it closes. Once a block is closed, a PULANG in a later block is `TANPA_MASUK` for that block instead of overwriting.
- Each block snapshots its own hours (`shift_mulai`/`shift_selesai`), so lateness and the target are per block. The target is the block's own duration, never a per-person override.
- A MASUK of block *n* while block *n−1* has no PULANG sets `info.pulang_terlewat` on the MASUK of *n−1*.
- The meal allowance still counts the day once.
- A block shift ignores a per-cell time override.

**`GET /hris/me/today`** adds:
- `blokAktif`: the open block if one exists, else the block the clock is in.
- `ketukanHariIni[]`: every punch of the day.

`masuk`, `pulang`, `targetMenit` and `bolehPulang` now describe `blokAktif`. `shift.blok` lists the blocks, and is `[]` for a plain shift.

### Roster (J6–J8)

| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | `/hris/roster` | `bulan=YYYY-MM`, `divisi` (shift kode) | HR: any Divisi. Kepala Divisi: their own. Returns `{bulan, divisi, hari[], kru[{user_id,nama,jabatan,allowed_dates[]}], sel[{u,d,t,m,s,n}], shift[], aturan, bolehDivisi}`. `allowed_dates` is the exact set of dates that belong to this Divisi for this User; roster rows and cells follow that historical membership. If a User's division history is incomplete, the existing current-placement view remains available until HR repairs it. `shift` = active shifts for this Divisi plus any code already used in the month |
| GET | `/hris/kelola/roster/ringkasan` | `bulan=YYYY-MM` | HR: all active shift Divisi; Kepala Divisi: only their shift Divisi; crew: 403. Returns `{bulan, mulai, tenggat, terkunci, divisi[]}`. Each Divisi includes heads, month-active crew, employed-day cell denominator, filled cells (including OFF/libur), percent, empty cells, last save, completion status, and warning count. |
| POST | `/hris/kelola/roster/selesai` | `{bulan, divisi_id, selesai, berubah?}` | HR or the Divisi's Kepala. Marks or clears completion; may be marked with empty cells and returns `sel_kosong`. Locked month: `409 periode_terkunci`. `berubah` is the status version for optimistic concurrency. A later changed roster save clears completion and audits the reason; no-op saves preserve it. |
| PUT | `/hris/roster` | `isi[{u,d,t,m?,s?,n?}]`, `hapus[{u,d}]`, `catatan?` (≤ 255, shown to HR) | Every row is checked against its work-date Divisi when complete history exists; incomplete history preserves the current-placement behavior for ordinary roster callers. A Kepala Divisi is limited to their Divisi and today onward (`403 tanggal_lewat` for past dates); no date in a locked period (`409 periode_terkunci`); shift known/active/for that date's Divisi (`422`); block shifts drop `m`/`s`. Leave codes (`CUTI`/`IZIN`/`LAIN`) cannot be stamped by hand (`422 cuti_tak_bisa_manual`), and leave-backed cells (a `CUTI`/`IZIN` cell, or an `OFF` cell with a `PH …` note, overlapping a DISETUJUI request) cannot be overwritten or cleared (`422 cuti_terkunci`) — cancel through the request flow instead. Rewriting a cell with the same code stays allowed. Answer `{isi, hapus, berubah, peringatan[]}`. Warnings never block. A save that changed a cell is logged in `hris_roster_simpan` (published directly, no HR approval) |
| GET | `/hris/roster/selisih-cuti` | HR, `bulan=YYYY-MM`, `divisi` | Cleanup report: leave cells with no approved request behind them `{data: [{user_id, nama, tanggal, kode_roster}]}` — manual stamps from before the lock, for HR to fix by hand (nothing is auto-deleted) |
| GET | `/hris/roster/rekap` | `bulan`, `divisi` | Per crew member: `per_shift{kode:n}`, `hari_kerja`, `hari_libur`, `kosong` |
| GET/PUT | `/hris/roster/aturan` | `maksBeruntun` (1–31), `jedaMin` (hours, 0–24) | PUT is HR only; stored in the Jadwal setting |
| GET | `/hris/me/jadwal` | `dari`, `sampai` (≤ 62 days) | Own cells `{tanggal, kode, nama, warna, mulai, selesai, blok[], libur}` |

**Default shift (J8):** `hris_karyawan.shift_bawaan` (set through `PATCH /hris/kelola/karyawan/{userId}`; it must be an active working shift). Attendance reads it before the old `shiftKru` map. `hris:impor-karyawan` fills empty values from `shiftKru`. `GET /hris/kelola/karyawan/{userId}` also returns `shift_lama` (the legacy `shiftKru` value, if any) as a transition hint; it is read-only and never written by HRIS.

`rosterHariMulai` is an HR setting (1–28, default 20). `hris:harian` creates one published monthly roster announcement from that day through month-end; a late run catches up only before the deadline. Kepala Divisi see an attention item from opening day until completion, escalating after the deadline. Rest-gap and consecutive-day warnings remain advisory.

## T — crew team roster, shift changes and head approval (issue #346)

Crew read the team roster and file one-person one-date shift changes;
the division head approves directly (HR fallback through Kelola).
CUTI/PH/IZIN keep their own flow and approvals in `HrisRequestService`.

Who may call:

- **Crew**: `tim/divisi`, `tim/roster`, own `tim/ubah-shift` rows, `tim/persetujuan` (only what they may decide: heads see their scope, plain crew get empty lists). No roster writes, no HR audit.
- **Head**: decides shift changes of their current division members (never self) through `tim/ubah-shift/{id}/putuskan`, plus their head-step CUTI/PH/IZIN through the existing `POST /hris/requests/{id}/decision`. Kantor and shift heads both resolve through the canonical HRIS map.
- **HR admin** (Admin Modul HRIS, superadmin `*`): decides fallback shift changes (division without a head, or the requester is a head themself) through the same putuskan endpoint, and reads `kelola/roster/riwayat`.

| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | `/hris/tim/divisi` | — | Active divisions `{id,kode,nama,jenis}` for the filter |
| GET | `/hris/tim/roster` | `dari`, `sampai` (≤ 31 days), `divisi` (code or `semua`; default own, else `semua`) | Per day: `kru[{user_id,nama,jabatan,divisi,milik_sendiri,status,shift}]`, `jumlah{dijadwalkan,tidak_masuk,belum_diatur}`, `masalah[]` (unknown shift codes, excluded from counts) |
| GET | `/hris/tim/ubah-shift` | `status?`, `page?`, `per_page?` | Own history, newest first |
| POST | `/hris/tim/ubah-shift` | `tanggal_kerja`, `shift_baru`, `alasan`, `idempotency_key` | `201` MENUNGGU, official roster untouched; same key + payload replays, same key + other payload is `409` |
| GET | `/hris/tim/ubah-shift/{id}` | — | Own detail with frozen before/after plus the live cell and a conflict flag; another person's id is `404` |
| GET | `/hris/tim/persetujuan/ubah-shift/{id}` | — | Decision detail for the requester's current division head only (never self); a plain crew member or another head gets `403` |
| POST | `/hris/tim/ubah-shift/{id}/batal` | `berubah` | Only the owner and only MENUNGGU |
| GET | `/hris/tim/persetujuan` | — | `{ubah_shift[], koreksi[], pengajuan[]}` the caller may decide (heads only; plain crew get empty lists) |
| POST | `/hris/tim/ubah-shift/{id}/putuskan` | `status` DISETUJUI/DITOLAK, `catatan?` (required on reject), `berubah` | Head in scope (never self) or HR fallback; final replay is authorized and idempotent; `APPLYING` can only be resumed by its frozen approver using the latest version; cancel/reject or another approver gets `409` |
| GET | `/hris/kelola/ubah-shift/{id}` | — | HR shift change detail (same shape as the crew detail); Admin HRIS only |
| GET | `/hris/kelola/roster/aktivitas` | `bulan?` YYYY-MM, `divisi?`, `peran?` HR/KEPALA, `page?`, `per_page?` | `{simpan[]}` one row per roster save, newest first: `{id, waktu, aktor, aktor_user_id, peran, divisi[], tanggal_dari, tanggal_sampai, jumlah_isi, jumlah_hapus, jumlah_berubah, catatan}`; Admin HRIS only |
| GET | `/hris/kelola/roster/riwayat` | `tanggal_dari/sampai`, `waktu_dari/sampai`, `divisi?`, `user?`, `q?`, `sumber?`, `simpan_id?`, `page?`, `per_page?` | `{event[], menunggu_hr[]}`: append-only cell events with before/after snapshots plus shift changes waiting for the HR fallback decider |

**Team roster meaning (schedule, never attendance):** a cell with a valid working shift is Dijadwalkan; a cell with a valid off/libur shift is Tidak masuk; no explicit cell is Belum diatur (shift bawaan never upgrades it; office/nonshift crew without cells stay Belum diatur). SPLIT counts once with both blocks; an end earlier than the start is marked `lintas_hari` on the work date. Unknown shift codes are listed under `masalah` with names and dates, never silently counted. Peer DTOs carry names, positions, divisions, dates, schedule status and working-shift detail only; nonworking/leave cells return `shift: null` to avoid revealing specific leave categories.

**Ubah shift rules:** one explicit working source cell; target must be a working active shift valid for the requester's division (OFF/CUTI/IZIN/SAKIT/non-working excluded); no past dates, no started source or target shifts (effective cell override or first block bound on the work date, WIB), no punched dates — those get a message to contact HR instead of a silent queue. The target snapshot clears source-cell time overrides and uses the target shift definition. One active request per crew per date. A manual edit after submit is a `409 sel_berubah` with the live cell, never an overwrite.

**Apply strategy:** approval first commits `APPLYING` with the frozen approver identity, time and note. The finalization transaction locks the request while it checks/writes the cell and records its event. Jadwal uses a row-locked compare against the source fingerprint captured at submit; manual/batch/clear writers share the same InnoDB row locks and deterministic cell order. When Jadwal is on the legacy connection, `updated_by` carries `HRIS-UBAH-SHIFT:<request-id>` so a retry can prove the operation identity after a crash. When Jadwal shares `core`, the cell write, request finalization and event are in the same core transaction. A retry resumes only the frozen approver's approval; target equality alone never proves application. If a legacy manual SQL write removes the operation marker while the request is still `APPLYING`, the system leaves it in that state for HR review instead of claiming success or allowing cancellation. Rejections and cancelled pendings never create cell events.

**Migration:** apply only `2026_10_24_090000_create_hris_ubah_shift_tables.php` on the `core` connection after reviewing `php artisan migrate:status`; it creates the HRIS request and event tables plus the source fingerprint. No legacy `jadwal_*` schema changes are required. Do not enable the feature before the migration is present.

## K — attendance corrections (koreksi absen)

Crew file a missing MASUK/PULANG for a past work date (max `koreksiMaksHari` days back, default 7)
with the clock time and reason; the division head approves directly (HR
fallback through Kelola). Approval writes the punch row; nothing lands in
`hris_ketukan` while MENUNGGU. One active request per crew per date and
direction; a recorded punch settles the date+direction first.

Who may call:

- **Crew**: own `tim/koreksi-absen` rows, plus `tim/persetujuan` (only what they may decide: heads see their scope, plain crew get empty lists).
- **Head**: decides corrections of their current division members (never self) through `tim/koreksi-absen/{id}/putuskan`.
- **HR admin** (Admin Modul HRIS, superadmin `*`): decides fallback corrections (division without a head, or the requester is a head themself) through `kelola/koreksi-absen/{id}/putuskan`, and reads `kelola/koreksi-absen`.

| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | `/hris/tim/koreksi-absen` | `status?`, `page?`, `per_page?` | Own history, newest first |
| POST | `/hris/tim/koreksi-absen` | `tanggal_kerja`, `arah` MASUK/PULANG, `jam` HH:MM, `alasan`, `idempotency_key` | `201` MENUNGGU, official punches untouched; past dates only (max `koreksiMaksHari` days back, `422 terlalu_lama` with `details.maks_hari`; locked period `409 periode_terkunci`); same key + payload replays, same key + other payload is `409` |
| GET | `/hris/tim/koreksi-absen/{id}` | — | Own detail; another person's id is `404` |
| GET | `/hris/tim/persetujuan/koreksi-absen/{id}` | — | Decision detail for the requester's current division head only (never self); a plain crew member or another head gets `403` |
| POST | `/hris/tim/koreksi-absen/{id}/batal` | `berubah` | Only the owner and only MENUNGGU |
| POST | `/hris/tim/koreksi-absen/{id}/putuskan` | `status` DISETUJUI/DITOLAK, `catatan?` (required on reject), `berubah` | Head in scope (never self) or HR fallback; approval writes the punch row then finalizes in one transaction; a punch recorded in between is `409` |
| GET | `/hris/kelola/koreksi-absen` | `status?`, `page?`, `per_page?` | `{data[], meta{..., menunggu_hr[]}}`: every correction plus the ones waiting for the HR fallback decider; Admin HRIS only |
| GET | `/hris/kelola/koreksi-absen/{id}` | — | HR correction detail; Admin HRIS only |
| POST | `/hris/kelola/koreksi-absen/{id}/putuskan` | `status`, `catatan?`, `berubah` | HR fallback decision; same verdict semantics as the head route; Admin HRIS only |

### Kotak keputusan badge count

| Method | Path | Notes |
|---|---|---|
| GET | `/hris/kelola/keputusan/jumlah` | `{data: {absen, koreksi, pengajuan, ubah, profil, lembur, klaim, dw_dadakan, dw_koreksi, total}}`, integers (`dw_dadakan` = waiting DW dadakan groups of the last 31 days; `dw_koreksi` = waiting DW koreksi absen; both 0 unless the caller is HRD). Replaces the eleven list calls the Kelola sidebar made per page. Needs `module:hris`; each kind follows the gate and scope of its own list endpoint for the caller (HR, Kepala Divisi or wakil, crew) |

Per kind, equal to the length the web derived from the original endpoints:
`absen` = `GET /hris/queue` (capped at 500); `pengajuan` = `requests` with status `MENUNGGU` plus `MENUNGGU_HRD`;
`koreksi` = `kelola/koreksi-absen` `meta.menunggu_hr`; `ubah` = `kelola/roster/riwayat` `data.menunggu_hr`;
`profil` = `kelola/perubahan-profil?status=MENUNGGU` (capped at 100); `lembur` and `klaim` = rows of last month and
this month (WIB) in any status except `DISETUJUI`/`DITOLAK`, counted once per id. A kind the caller may not decide (`403` on
the original endpoint) is `0`. A source that fails is `null` (unknown) while the call stays `200`; `total` sums the non-null kinds.

**Koreksi rules:** past work dates only, at most `koreksiMaksHari` days back (older goes to HR directly), never inside a locked period (checked again on approval); clock time is WIB HH:MM converted to server epoch ms; the approved punch carries the request reason (`alasan_kru`), the decider (`diputus_oleh/at`, `nota`), status VALID (so the meal allowance, Kehadiran and PH count it; migration `2026_10_27_090000` turns earlier DISETUJUI punches VALID) and a roster snapshot when the date is scheduled (`shift_sumber` JADWAL, else NONE); rejections and cancelled pendings never create punches. An approved PULANG on a shift that crosses midnight (window `selesai` <= `mulai`, or the MASUK punch is `lintas_hari`) whose `jam` is not after the MASUK punch (without a MASUK: not after the shift start) is stored on the NEXT calendar day, like a real overnight clock-out; `tanggal_kerja` stays the start day.

**Migration:** apply `2026_10_26_090000_create_hris_koreksi_absen.php` on the `core` connection after reviewing `php artisan migrate:status`; it creates only `hris_koreksi_absen`. Do not enable the feature before the migration is present.

**Audit boundary:** `hris_roster_event` starts at deploy (manual/batch/clear edits, approved shift changes, and finalized leave requests). It does not backfill past manual SQL or legacy panel writes; those stay out of scope and are documented as such.

## Machine contract (openapi.json, plan 024)

`docs/api/openapi.json` is the machine-readable twin of this file for the
request/balance surface; `packages/api` in the sibling repo generates types
from it. The `HrisRequest`, `HrisRequestTahap`, `HrisBalanceSummary`,
`HrisBalanceRow`, `HrisBalanceBatch`, `HrisBalanceMutation` and
`HrisDirektoriItem` components pin the shapes `HrisRequestService::shape()`,
`HrisBalanceService::ringkas()`, `::riwayat()` and
`HrisKaryawanService::bentukDirektori()` return (`HrisDirektoriItem` enforces
`additionalProperties: false` over `{id, nama, jabatan, divisi}` with `null`
for unmapped `jabatan`/`divisi`). `tests/Unit/HrisOpenApiTest.php` fails the
build when the code and the components drift apart — when you add a response
key here, add it there too. Other hris paths keep the generic `Success`/`Error`
refs.

## For laksamana-hris

`packages/api` generates types from `openapi.json` (tag `hris`). Web PWA:
login (name + PIN) → Beranda (`me/today` with `perhatian[]`) → enrol
(`faces/me` with consent) → punch (`punches` with camera + GPS). Kelola:
queue + decisions (send `berubah`, handle `409` by reloading), faces,
locations, settings. Face photos and descriptors never leave the server
except through the two HR photo streams.


## Rekrutmen Fase 3: konversi lamaran

`GET /hris/lamaran/{id}/konversi` memberi pratinjau kandidat, penawaran diterima,
`akun_mirip`, `dw_mirip` (`{id, nama, status}` atau `null`), status konversi,
langkah, dan `berubah` (versi Lamaran untuk POST). `dw_mirip` dicocokkan dengan nomor HP setelah normalisasi DW.

| Method | Path | Body dan perilaku |
|---|---|---|
| GET | `/hris/lamaran/{id}/konversi` | HR/superadmin membaca pratinjau tanpa menulis |
| POST | `/hris/lamaran/{id}/konversi` | KARYAWAN: `{jabatan_id, status_kerja, tanggal_mulai, pin?, pakai_user_id?, gaji_pokok?, berubah}`. PEKERJA_HARIAN: `{pakai_dw_id?, berubah}` |

Karyawan dibuat dengan User, data Karyawan, gaji pokok dari penawaran BULAN, lalu
onboarding. Langkah yang gagal dapat dilanjutkan lewat POST yang sama; User dan
Karyawan yang sudah dibuat dipertahankan. Jika nama User telah dipakai, API
mengembalikan `409 nama_dipakai` beserta `details.akun_mirip`; pilih akun itu
dengan `pakai_user_id`. User yang sudah menjadi Karyawan menghasilkan `409
sudah_karyawan`.

Pekerja Harian ditulis melalui `DwService::savePekerja` tanpa id. Nomor HP
terdaftar menghasilkan `409 hp_dw_dipakai` dengan `details.dw_mirip`; HR dapat
memilih baris itu melalui `pakai_dw_id`, yang hanya menautkan lamaran dan tidak
mengubah data DW. Status konversi adalah `BELUM`, `SELESAI`, atau
`PERLU_DILANJUTKAN`. Langkah `akun_karyawan`, `gaji`, `onboarding`, dan `dw`
menyimpan status `ok`/`gagal`, pesan, serta waktu. Sukses final mencatat audit
`lamaran_bergabung`. Versi usang menghasilkan `409 version_conflict`; payload
tidak valid menghasilkan `422 validation_failed`.

## Kontrak & dokumen (F13)

Kontrak kerja per karyawan dan arsip dokumen pribadi. Tabel `hris_kontrak` dan
`hris_dokumen` (core); berkas disimpan di disk privat (`hris-kontrak/`,
`hris-dokumen/`) dengan nama acak. Tipe berkas dibaca dari isinya: PDF, JPEG,
atau PNG, maksimal 10 MB. Berkas tidak pernah dikirim sebagai path; unduh lewat
endpoint di bawah (`Cache-Control: private, no-store`, `nosniff`).

Siapa yang boleh:

- **Kontrak, baca dan tulis**: HR saja (`isHr`), termasuk riwayat dan berkas, karena berkas
  kontrak memuat gaji dan `catatan` milik HR. Kepala Divisi, Pengelola Roster non-HR, dan kru
  mendapat `403` (`Kontrak karyawan hanya untuk HR.`).
- **Dokumen**: HR saja (`isHr`), termasuk untuk membaca. Kepala Divisi, Pengelola Roster
  non-HR, dan pemilik dokumen mendapat `403`.
- **Kru** membaca kontrak sendiri lewat `me/kontrak`; pemiliknya selalu diambil dari token.

| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | `/hris/kelola/karyawan/{userId}/kontrak` | — | `data[]` terbaru dulu (bentuk di bawah), `meta` = `{aktif_id, pkwt_total_hari, pkwt_mendekati_batas, pkwt_lewat_batas}` |
| POST | `/hris/kelola/karyawan/{userId}/kontrak` | multipart atau JSON: `jenis` (PROBATION, PKWT, PKWTT, MAGANG), `mulai`, `akhir?`, `catatan?`, `gaji_baru?` (rupiah bulat ≥ 1), `berkas?` | `201`. Hasil: baris + `peringatan[]` (+ `gaji_baru: {pokok, berlaku_tanggal}` bila dikirim). `gaji_baru` hanya untuk jenis PKWT/PKWTT pada karyawan yang tepat sebelum `mulai` berstatus PROBATION (kontrak sebelumnya PROBATION, atau tanpa kontrak dan `status_kerja = PROBATION`), selain itu `422 validation_failed` ("Gaji baru hanya untuk karyawan yang lulus probation."). Dalam transaksi yang sama dijadwalkan perubahan gaji lewat `jadwalkanPerubahan` (`berlaku_bulan` = bulan `mulai`, `berlaku_tanggal` = `mulai`, `null` bila tanggal 1, tunjangan tetap, audit `perubahan_gaji_dijadwalkan`). Run bulan itu atau sesudahnya terkunci → `409 run_terkunci` dan kontrak batal dibuat |
| PATCH | `/hris/kelola/kontrak/{id}` | `mulai?`, `akhir?`, `catatan?`, `berkas?` (mengganti file) | Jenis tidak bisa diubah (batalkan lalu buat ulang). Baris batal: `409 kontrak_dibatalkan`. **Multipart**: PHP tidak mengurai unggahan lewat PATCH, jadi kirim `POST` dengan field `_method=PATCH` |
| POST | `/hris/kelola/kontrak/{id}/batal` | `alasan` (wajib, maks 255) | Batal lunak; baris tetap tampil dengan status `DIBATALKAN`. `409 kontrak_dibatalkan` bila sudah batal |
| GET | `/hris/kelola/kontrak/{id}/berkas` | — | File. Pembacaan oleh selain pemilik dicatat audit `kontrak_berkas_dibuka` |
| GET | `/hris/me/kontrak` | — | Kontrak sendiri yang tidak batal; tanpa `catatan`, `dibuat_oleh`, `diputus_oleh`, `alasan_batal` |
| GET | `/hris/me/kontrak/{id}/berkas` | — | `404` kecuali baris milik pemanggil dan tidak batal |
| GET | `/hris/kelola/karyawan/{userId}/dokumen` | — | Dokumen yang belum dihapus, tanggal berlaku terdekat dulu |
| POST | `/hris/kelola/karyawan/{userId}/dokumen` | multipart: `kategori` (KTP, KK, NPWP, BPJS, IJAZAH, SERTIFIKAT, LAINNYA), `judul` (maks 120), `berlaku_sampai?`, `catatan?`, `berkas` (wajib) | `201` |
| PATCH | `/hris/kelola/dokumen/{id}` | `kategori?`, `judul?`, `berlaku_sampai?`, `catatan?` | Berkas tidak diganti: hapus lalu unggah ulang |
| DELETE | `/hris/kelola/dokumen/{id}` | — | Hapus lunak (`dihapus_at`); file tetap di disk |
| GET | `/hris/kelola/dokumen/{id}/berkas` | — | File. Setiap pembacaan dicatat audit `dokumen_dibuka` |

**Item kontrak:** `id` (`null` untuk entri profil), `sumber` (`kontrak` | `profil`), `jenis`, `mulai`,
`akhir` (`null` hanya untuk PKWTT), `sisa_hari` (hari dari hari ini WIB ke `akhir`, negatif bila lewat,
`null` tanpa `akhir`), `status` (`AKTIF` | `AKAN_DATANG` | `SELESAI` | `DIBATALKAN`), `keputusan`
(`DIPERPANJANG` | `DIANGKAT` | `DIAKHIRI` | `null`), `diputus_at`, `berkas{nama,mime,ukuran,url}|null`,
`dibatalkan_at`. Tampilan HR menambah `catatan`, `diputus_oleh`, `dibuat_oleh`, `dibatalkan_oleh`,
`alasan_batal`, `berubah`.

**Item dokumen:** `id`, `user_id`, `kategori`, `judul`, `berlaku_sampai`, `sisa_hari`, `catatan`,
`berkas{nama,mime,ukuran,url}`, `diunggah_oleh`, `created_at`.

**Aturan kontrak**

- *Kontrak aktif* = baris tidak batal dengan `mulai` terbaru yang `<=` hari ini (WIB). Baris dengan
  `mulai` di masa depan berstatus `AKAN_DATANG`.
- Validasi: PROBATION, PKWT, dan MAGANG wajib `akhir`; PKWTT tidak boleh punya `akhir`; `akhir >= mulai`.
  Rentang tanggal tidak boleh tumpang tindih dengan baris tidak-batal lain milik orang yang sama
  (`422 kontrak_tumpang_tindih`); PKWTT tanpa akhir menutup semua tanggal sesudahnya.
- Setiap tambah, ubah, dan batal menyinkronkan `status_kerja`, `akhir_kontrak`, `akhir_percobaan` di
  `hris_karyawan` dari kontrak aktif: PROBATION → `PROBATION` + `akhir_percobaan`; PKWT → `KONTRAK` +
  `akhir_kontrak`; PKWTT → `TETAP` + `akhir_kontrak=null`; MAGANG → `MAGANG` + `akhir_kontrak`.
  `akhir_percobaan` tidak disentuh bila kontrak aktif bukan PROBATION. Perubahan `status_kerja` ditulis ke
  `riwayat` karyawan dan dicerminkan ke akun Office. Pembaca gaji dan cuti tetap membaca kolom itu.
  Kontrak yang baru mulai hari ini disinkronkan oleh `hris:harian`. Bila baris terakhir dibatalkan,
  kolom dibiarkan apa adanya (HR boleh mengoreksinya lewat `PATCH kelola/karyawan`).
- Tanpa backfill: karyawan tanpa baris kontrak tidak-batal mendapat satu entri `sumber: profil` (id `null`,
  hanya baca) yang dibentuk dari `status_kerja`/`tanggal_gabung`/`akhir_*` bila `status_kerja` terisi.
- Baris baru yang mulai sesudah baris sebelumnya, dan baris sebelumnya belum punya `keputusan`, otomatis
  memutuskannya: jenis baru PKWTT → `DIANGKAT`, selain itu `DIPERPANJANG` (`diputus_at/oleh` terisi).
  Membatalkan baris baru itu menarik keputusan otomatis tersebut bila tidak ada baris lain sesudahnya.
- `keluar` dengan `alasan=KONTRAK_HABIS` mengisi `keputusan=DIAKHIRI` pada kontrak aktif yang belum
  diputuskan; `batal-keluar` menghapus `DIAKHIRI`.
- Batas PKWT 5 tahun: `pkwt_total_hari` = jumlah `(akhir - mulai + 1)` semua PKWT tidak-batal.
  `pkwt_mendekati_batas` bila `>= 5*365-90` (1735), `pkwt_lewat_batas` bila `> 5*365` (1825).
- Importer Talenta (`hris:impor-karyawan`) hanya membuat karyawan baru dan tidak pernah menimpa
  karyawan yang sudah ada, jadi kolom status/tanggal kontrak orang yang punya baris kontrak tidak berubah.

**Perhatian HR** (hanya HR, hanya karyawan aktif; `PENGINGAT_HARI=30`, `MENDESAK_HARI=14`):

| kode | kondisi | tingkat | layar |
|---|---|---|---|
| `kontrak_segera_habis` | kontrak aktif PROBATION/PKWT/MAGANG, `akhir` dalam [hari ini, +30], belum diputuskan | `penting` bila yang terdekat <= 14 hari, selain itu `info` | `/kelola/karyawan?saring=kontrak` |
| `kontrak_lewat` | kontrak aktif dengan `akhir` < hari ini, belum diputuskan | `penting` | idem |
| `kontrak_data_kurang` | `status_kerja` kosong, atau PROBATION tanpa `akhir_percobaan`, atau KONTRAK/MAGANG tanpa `akhir_kontrak` (dibaca dari kolom `hris_karyawan`) | `info` | idem |
| `pkwt_batas` | `pkwt_mendekati_batas` atau `pkwt_lewat_batas` | `penting` bila ada yang lewat, selain itu `info` | idem |
| `dokumen_segera_habis` | dokumen belum dihapus dengan `berlaku_sampai <=` hari ini + 30 (yang sudah lewat ikut) | `penting` bila ada yang sudah lewat, selain itu `info` | `/kelola/karyawan?saring=dokumen` |

Setiap item satu baris dengan jumlah; `kontrak_segera_habis` menyebut yang terdekat, mis.
"3 kontrak berakhir dalam 30 hari. Terdekat: Andi Uji, Sab, 14 Nov 2026 (masa percobaan)."
Karyawan tanpa baris kontrak dinilai dari entri profilnya. Beda dengan `cuti_data_kurang`
(jatah cuti bulanan): `kontrak_data_kurang` bicara soal status dan tanggal kontrak.

**Error:** `kontrak_dikelola`, `kontrak_tumpang_tindih`, `kontrak_dibatalkan` (409), `berkas_tipe_salah`,
`berkas_terlalu_besar`, `berkas_tidak_valid`, `berkas_gagal_unggah`, `berkas_wajib` (dokumen), semuanya `422`
kecuali yang dicatat; `validation_failed` untuk tanggal, jenis, kategori, dan judul.

## Delegasi persetujuan (F12)

Saat Kepala Divisi sedang tidak ada (cuti, sakit), antrean persetujuan Divisi-nya macet. HR menunjuk
**wakil** untuk satu Divisi dan satu Kepala selama rentang tanggal; selama rentang itu wakil memutus
Tahap Kepala Divisi tersebut. Tabel `hris_delegasi` (core); kolom `mewakili_id` dan `mewakili` di
`hris_pengajuan_tahap`.

Siapa yang boleh: **HR saja** (`isHr`) untuk semua endpoint di bawah. Kepala Divisi, Pengelola Roster
non-HR, dan kru mendapat `403` (`Delegasi persetujuan hanya bisa dilakukan HR/admin modul HRIS.`).

| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | `/hris/kelola/delegasi` | `status?` (`aktif`, `mendatang`, `selesai`, `semua`), `divisi?` (kode) | `data[]` terbaru dulu. `selesai` = lewat atau dibatalkan |
| POST | `/hris/kelola/delegasi` | `divisi` (kode), `kepala_user_id`, `wakil_user_id`, `mulai`, `sampai`, `alasan` (maks 200) | `201`. Lihat validasi di bawah |
| POST | `/hris/kelola/delegasi/{id}/batal` | `alasan?` (maks 200) | Batal lunak; baris tetap tampil `DIBATALKAN`. `409 delegasi_dibatalkan` bila sudah batal |
| GET | `/hris/kelola/delegasi/kepala` | — | Bahan form: tiap Divisi aktif yang punya Kepala |

**Item delegasi:** `id`, `divisi` (kode; kode Jadwal untuk Divisi shift), `divisi_id`, `divisi_nama`,
`kepala_user_id`, `kepala_nama`, `wakil_user_id`, `wakil_nama`, `mulai`, `sampai` (inklusif, WIB), `alasan`,
`status` (`AKTIF` | `AKAN_DATANG` | `SELESAI` | `DIBATALKAN`), `dibuat_oleh`, `dibatalkan_at`,
`dibatalkan_oleh`, `alasan_batal`, `berubah`.

**Item `kelola/delegasi/kepala`:** `divisi`, `divisi_id`, `nama`, `jenis`, `kepala[]` =
`{user_id, nama, cuti_hari_ini, cuti_mendatang[{jenis,dari,sampai}]}` (cuti DISETUJUI dalam 30 hari),
`delegasi_aktif[]` (item delegasi yang berlaku hari ini).

**Validasi (`422` bila gagal):** `divisi` harus Divisi aktif; `kepala_user_id` harus Kepala Divisi itu saat
ini (`bukan_kepala_divisi`); wakil bukan Kepala yang diwakili dan masih karyawan aktif
(`karyawan_nonaktif`); `mulai` dan `sampai` `YYYY-MM-DD`, `sampai >= mulai`, paling banyak 60 hari
inklusif, `sampai` belum lewat; `alasan` wajib, maks 200; tidak ada delegasi tidak-batal lain untuk
(`divisi`, `kepala_user_id`) yang tumpang tindih (`delegasi_tumpang_tindih`). Delegasi tidak berantai:
hanya Kepala sungguhan yang bisa diwakili, dan delegasi lapuk bila orang itu tidak lagi Kepala Divisi.

**Apa yang didapat wakil** (hanya selama `mulai <= hari ini <= sampai`, WIB, dan tidak dibatalkan):

- Antrean + hak memutus **Tahap Kepala** untuk Divisi itu: pengajuan CUTI/PH/IZIN (`tim/persetujuan`,
  `requests/{id}/decision`), lembur dan klaim (`lembur|klaim/{id}/kepala` dan daftarnya, termasuk foto struk
  klaim), koreksi absen, ubah shift, dan antrean absen (`queue`, `queue/{id}/decision`).
- **Tidak** mendapat hak baca Kepala: `lingkup` di `me/today` tetap `sendiri`; ketukan tim, roster, profil,
  KPI, skor, dan rekap tetap 403 seperti kru biasa.
- Tidak bisa memutus pengajuannya sendiri, dan tidak bisa memutus pengajuan yang diajukan Kepala yang
  diwakilinya (tetap HR). Untuk koreksi absen dan ubah shift, pengajuan oleh Kepala mana pun tetap ke HR.

**Jaring pengaman (HR mengambil Tahap Kepala).** Selain Divisi tanpa Kepala (aturan lama), HR juga boleh
memutus Tahap Kepala Divisi bila semua Kepalanya sedang cuti: ada pengajuan `DISETUJUI` jenis
`CUTI`/`PH`/`IZIN` dengan `tgl_mulai <= hari ini <= tgl_selesai` — dan tidak ada delegasi aktif untuk Divisi
itu. Bila ada delegasi aktif, atau ada Kepala yang tidak sedang cuti, HR tidak bisa mengambil tahap itu.

**Jejak keputusan.** Tahap `ATASAN_LANGSUNG`/`KEPALA_DIVISI` yang diputus wakil membawa `mewakili_id` dan
`mewakili` (nama Kepala) di `tahapan[]` pengajuan (`GET requests`, `requests/{id}`, `tim/persetujuan`,
`decision`), sehingga UI bisa menulis "Diputus oleh Budi, mewakili Arif" (`oleh_id` = wakil). Kunci itu `null`
untuk keputusan Kepala sungguhan atau HR. Untuk alur lain (pengajuan tanpa tahapan lama, lembur, klaim,
koreksi absen, ubah shift, antrean absen) jejaknya ada di audit: aksi yang sama seperti biasa dengan
`data.mewakili` (nama) dan `data.mewakili_id`; antrean absen memakai aksi `ketukan_diputus_mewakili`.
Audit pembuatan/pembatalan: `delegasi_dibuat`, `delegasi_dibatalkan`.

**`GET /hris/me/today`** menambah `mewakili: [{divisi, divisi_nama, kepala_nama, sampai}]` (`[]` bila tidak
mewakili siapa pun). Aplikasi kru menampilkan layar Persetujuan (`/persetujuan`) bila `lingkup === 'divisi'`
**atau** `mewakili` tidak kosong.

**Perhatian**

| kode | untuk | kondisi | tingkat | layar |
|---|---|---|---|---|
| `mewakili_kepala` | wakil | satu item per delegasi aktif: "Kamu mewakili {Kepala} ({Divisi}) sampai {tgl}. Persetujuan divisi ini masuk ke antreanmu." | `info` | `/persetujuan` |
| `kepala_cuti_tanpa_wakil` | HR saja | Kepala cuti DISETUJUI hari ini sampai 3 hari ke depan, dan Divisi-nya tanpa Kepala lain yang tersedia serta tanpa delegasi pada hari-hari itu: "Arif (Bar) cuti 18–20 Nov tanpa wakil. Persetujuan Bar akan masuk ke HR." | `info` | `/kelola/delegasi` |

`pengajuan_menunggu` kini juga muncul untuk wakil (hitungan Divisi yang diwakili, layar `/persetujuan`).

## Akun Pekerja Harian (DW) (#427, fase 1)

A Pekerja Harian (DW module, `dw_pekerja`) logs in to HRIS with their own login so they can see
their shifts and enrol their face. Punching comes in phase 2.

- **Not an Office User.** The login lives only in `hris_dw_akun` (core): `dw_id` UNIQUE, `login`
  UNIQUE, `pin_hash` (bcrypt), `aktif`. Nothing is written to the shared `users` table, so the old
  Office (PHP account backend) and every Office roster/list never see a DW. The DW tables are never altered.
- **Login:** the DW's normalised phone (`08…`; `+62…`/`62…` are accepted), or `dw.<dwId>` when the phone
  is empty. The 6-digit PIN is random and returned only by the call that sets it.
- **Sign-in:** the normal `POST /auth/login`. When no staff User matches, the DW login is tried
  (phone + PIN); same rate limiter and the same `401 invalid_credentials` for every failure (unknown
  phone, wrong PIN, inactive, DW no longer `AKTIF`). The answer has `user.jenis = "DW"`, `user.dw_id`,
  `modules: []`. The token's owner is the DW login (morph alias `dw_akun`).
- **Principal id:** HRIS code sees the DW as `dw:<dwId>` (faces use it as `user_id`); staff ids never start with `dw:`.
- **Active** iff the DW status is `AKTIF`. This is checked at login and on **every** DW request
  (a change in the old Office takes effect at once, no job needed); DW save/delete also sets `aktif`
  and revokes the tokens. A PIN reset revokes the tokens too.
- **Gate:** the global `api` middleware `BatasiAkunDw` lets a DW token reach only `hris/me/today`,
  `hris/me/dw-jadwal`, `hris/me/dw-riwayat`, `hris/me/dw-upah`, `hris/me/dw-koreksi` (+ `/{id}/batal`), `hris/faces/me`, `…/cek`, `…/tambah`, `POST hris/punches` and `auth/logout`.
  Every other `/api/v1` route (HRIS or any module) answers `403 dw_tidak_berhak`; `module:` gates give
  a DW no module (only `hris` passes, and only inside that allow-list). `POST /hris/punches` answers
  `403 absen_dw_belum_aktif` ("Absen DW belum aktif.") until the `absenDw` setting is on (see Settings).

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/hris/me/today` | all | Now also `jenis` (`KARYAWAN`\|`DW`), `dw_id` (null for staff) and `nama` |
| GET | `/hris/me/dw-jadwal` | DW login | `{dw_id, hari_ini, dari, sampai, shift, absen_dw, rows[{id, tgl, mulai, selesai, divisi, posisi, status:'DISETUJUI', catatan, hadir, hadir_nota, hadir_sumber, absen}]}`: own approved assignments, 7 days back to 30 ahead, by date. `shift` is today's assignment in the roster-shift shape or `null`; `absen_dw`, `hadir_sumber` and `absen` are explained under "DW punching". Staff: `403 bukan_dw` |
| GET | `/hris/dw/{dwId}/akun` | DW HRD | `{ada, status BELUM_ADA\|AKTIF\|NONAKTIF, principal_id, login, aktif, wajah_terdaftar}`; never the PIN. Non-HRD `403 forbidden`, unknown DW `404` |
| POST | `/hris/dw/{dwId}/akun` | DW HRD | Creates the login (`201`) or resets the PIN of the existing one (`200`, tokens revoked). `{baru, principal_id, login, pin, aktif, status}`; the `pin` is in this answer only |
| GET | `/hris/dw/dadakan` | HRD | Dadakan queue, see "DW dadakan" |
| POST | `/hris/dw/dadakan/sahkan` | HRD | Validate a dadakan, see "DW dadakan" |
| POST | `/hris/dw/dadakan/tolak` | HRD | Reject a dadakan, see "DW dadakan" |
| GET | `/hris/me/dw-riwayat` | DW login | Own month, see "DW riwayat, upah, koreksi" |
| GET | `/hris/me/dw-upah` | DW login | Own weekly pay, see below |
| GET | `/hris/koreksi-absen/{id}/foto` | owner, HR, deciding head | Evidence photo. New corrections send `foto` (base64 JPEG), required unless `HRIS_KOREKSI_WAJIB_FOTO=false` |
| GET/POST | `/hris/me/dw-koreksi` | DW login | List / file own koreksi, see below |
| POST | `/hris/me/dw-koreksi/{id}/batal` | DW login | Cancel while MENUNGGU |
| GET | `/hris/dw/koreksi` | HRD | DW koreksi queue |
| POST | `/hris/dw/koreksi/{id}/putus` | HRD | Decide a DW koreksi |

#### DW punching (#427 phase 2)

A DW punches on their own phone with the same rules as staff: login + face + GPS (location radius,
face match, `toleransiTelat`, queue reasons). It is on only when `absenDw.mulai` is set (Settings).

- **Schedule.** A DW has no roster: their shift is their `DISETUJUI` `dw_ajuan` of the work date,
  shaped like a roster shift: `{kode: posisi, mulai, selesai, lintas_hari, sumber: "DW", libur: 0, blok: [], ajuan_id, divisi, posisi, urutan, jumlah}`.
  With two assignments on one day the one whose window (widened by `awalMenit` before and
  `pulangLewatMenit` after) contains the time is used, else the nearest upcoming, else the first.
  `urutan` (1-based, by start time) is also the punch `blok`, so each assignment keeps its own MASUK/PULANG pair.
  No assignment = no shift: the punch is a dadakan (see "DW dadakan" below).
  The PULANG belongs to the assignment of its MASUK (also across midnight).
- **Punch rows.** `info.ajuan_id` (+ `divisi`, `posisi`) is stored on every DW ketukan. `GET /hris/punches` and
  the queue show the DW's name and the assignment's divisi (`user_id` is `dw:<dwId>`). A scheduled DW punch waits in the
  HR queue like any other (only HR sees it; a Kepala's scope is staff of the divisi). A dadakan punch never shows in
  `GET /hris/queue` nor in `kelola/keputusan/jumlah.absen`; it is decided only in the dadakan queue.
- **No `belum_pulang` lock** for a DW: a forgotten clock-out never blocks the next shift (`sisaKemarin` is always null).
- **Automatic kehadiran.** A VALID MASUK (at once, or when HR approves a queued one) sets the assignment's
  `hadir` to `TELAT` (`telat_menit > 0`) else `HADIR`, with `hadir_oleh = "ABSEN"`, `hadir_at = now`,
  `hadir_nota = "Masuk HH:MM"`, only while `hadir` is empty or `hadir_oleh` is already `ABSEN`. A manual
  value (Konfirmasi Kehadiran) is never overwritten. Pay rules are unchanged (only `ALFA` is unpaid).
- **`me/today` for a DW** (extra keys): `shift` (sumber `DW`), `absen_dw: {aktif, alasan: ''|'belum_aktif'|'divisi', mulai}`
  and `ajuan_hari_ini: [{id, tgl, mulai, selesai, divisi, posisi, status, catatan, hadir, hadir_nota, hadir_sumber, absen}]`.
  While the switch is off there are no `belum_masuk`/`belum_pulang` reminders. Staff `me/today` is unchanged.
- **`hadir_sumber`** (`'ABSEN'` when `hadir_oleh = ABSEN`, `'MANUAL'` when a person set it, `''` when untouched) and
  **`absen`** `{masuk: 'HH:MM'|null, pulang: 'HH:MM'|null, lupa_pulang: bool, masuk_status: 'VALID'|'MENUNGGU'|null}|null`
  (null when no non-rejected punch exists for the assignment) are added to the v1 assignment shape of
  `GET /dw/assignments`, `GET /dw/assignments/{id}`, `GET /dw/overview` (`ajuan[]`) and the `me/dw-jadwal`/`me/today` rows.
  The legacy `getAll`/`jadwalDW` bytes are unchanged.
- **Face reset** works for a DW id: `DELETE /hris/faces/dw:<dwId>` (the `{userId}` routes accept `:`);
  `GET /hris/faces` lists DW faces with the DW name.

#### DW dadakan (#427 phase 3)

A DW who punches on a day with **no approved assignment** is a *dadakan*. The punch is allowed whenever
`absenDw.mulai <= today`, whatever `absenDw.divisi` says (that list only limits scheduled punches and the ALFA job).
`absen_dw.aktif` on `me/today` and `me/dw-jadwal` follows the same rule: without an assignment it is `true` once the switch is on.
Until 06:00 WIB `me/today` keeps last night's work date while its dadakan MASUK has no PULANG, so the DW can still clock out.
The reason (`alasan`) stays required and the punch is always `MENUNGGU` (`alasan_antrean` `TANPA_SHIFT`, plus `LUAR_AREA`/`WAJAH` as usual),
even when `tanpaShiftBoleh` is on. The ketukan has `info.dadakan = true` and `info.ajuan_id = null`; its PULANG is dadakan too.
Membership rule (one place, `HrisDwKehadiranService::adalahDadakan`): a `dw:` punch with `info.dadakan` or with no `info.ajuan_id`.
Those punches are excluded from `GET /hris/queue` and its counts, so nobody decides one twice.

Who: **only HRD**, meaning the DW module's HRD rule (`peran.hrd` of `/dw/overview`) **or** HRIS HR (Lingkup `semua`). Heads and
everybody else get `403 forbidden` (checked before the body is validated); a DW token gets `403 dw_tidak_berhak`.
Pay needs no new rule: validating makes an approved assignment exist, and `HrisUpahHarianService` pays it (tarif of the posisi
plus `tambahanPanjang` when longer than `jamDasar`).

`GET /hris/dw/dadakan?status=MENUNGGU|SEMUA&dari=YYYY-MM-DD&sampai=YYYY-MM-DD`, `status` default `MENUNGGU`, work dates
(`sampai` default today WIB, `dari` default 30 days earlier = 31 days; more than 93 days is `422`). `data`, oldest day first:

```json
[{"key": "DWx1|2026-11-15", "dw_id": "DWx1", "nama": "Budi", "hp": "0812...", "tgl": "2026-11-15",
  "alasan": "Dipanggil mendadak",
  "masuk":  {"id": "01k...", "jam": "09:10", "status": "MENUNGGU", "dalam_area": true, "jarak_m": 35, "wajah_cocok": true},
  "pulang": {"id": "01k...", "jam": "15:40", "status": "MENUNGGU", "dalam_area": true, "jarak_m": 40, "wajah_cocok": true},
  "lupa_pulang": false, "status": "MENUNGGU", "ajuan_id": null,
  "ajuan_hari_itu": [{"id": "AJ...", "mulai": "08:00", "selesai": "12:00", "divisi": "floor", "posisi": "Waiter", "status": "MENUNGGU", "hadir": ""}],
  "usulan": {"mulai": "09:00", "selesai": "16:00"}}]
```

One row per DW per work date. `masuk`/`pulang` are `null` when absent (`jarak_m` null when unknown, `wajah_cocok` null when no face
is enrolled). `status`: `MENUNGGU` (HRD has not decided), `DISAHKAN` (punches linked, `ajuan_id` set), `DITOLAK` (every punch
rejected). `lupa_pulang`: MASUK without PULANG and older than 16 hours (or flagged by the job). `ajuan_hari_itu` = that DW's `MENUNGGU`/`DISETUJUI`
assignments of the date (what `sahkan` can link). `usulan`: MASUK rounded down and PULANG rounded up to 30 minutes; with no PULANG, MASUK + `jamDasar`
(may cross midnight). `hp` is the raw DW phone. Punches, names and assignments are read in one query each.

`POST /hris/dw/dadakan/sahkan`, body either `{dw_id, tgl, ajuan_id}` or `{dw_id, tgl, divisi, posisi, mulai, selesai, catatan?}`.
With `ajuan_id`: an assignment of that DW and date in `MENUNGGU` (approved by this call) or `DISETUJUI`; any other status or owner is `422`.
Without: a new assignment `DISETUJUI`, `catatan` default `"Dadakan, disahkan dari absen"`, decided by the HRD's name. Then the punches
get `info.ajuan_id`, become `VALID` through the staff decision path (`diputus_oleh`/`diputus_at`/audit `ketukan_diputus`, plus audit `dw_dadakan_disahkan`),
and the assignment gets `hadir = HADIR`, `hadir_oleh = ABSEN`, `hadir_nota = "Dadakan · Masuk HH:MM"` (a manual `hadir` is kept).
The DW module's rules apply: clash with another `MENUNGGU`/`DISETUJUI` shift (also across midnight) is `422 overlap`
(`details` = the clashing shift), an unknown or inactive DW and bad hours are `422 rejected` with the DW message.
A locked payroll period is `409 periode_terkunci`. If a later step fails the punches roll back and an assignment created or approved by this call is set back (`BATAL`/`MENUNGGU`).

```json
{"key": "DWx1|2026-11-15", "dw_id": "DWx1", "tgl": "2026-11-15", "ajuan_id": "AJ...", "baru": true, "hadir": "HADIR",
 "ketukan": [{"id": "01k...", "arah": "MASUK", "status": "VALID"}, {"id": "01k...", "arah": "PULANG", "status": "VALID"}]}
```

Errors: `404 not_found` (no dadakan punch that day), `409 sudah_disahkan` (already linked: a retry is safe), `409 sudah_ditolak`, `422 validation_failed`.

`POST /hris/dw/dadakan/tolak`, body `{dw_id, tgl, catatan}` (`catatan` required, becomes the punch `nota`): the waiting punches become `DITOLAK`
(same path as the queue, audit `ketukan_diputus` + `dw_dadakan_ditolak`). No assignment, so nothing is paid. Answer
`{key, dw_id, tgl, status: "DITOLAK", ketukan: [{id, arah, status}]}`; same `404`/`409` as above. The DW may punch that day again; it comes back as `MENUNGGU`.

DW side: `GET /hris/me/dw-jadwal` and `GET /hris/me/today` add `dadakan: [{tgl, masuk: 'HH:MM'|null, pulang: 'HH:MM'|null, status: 'MENUNGGU'|'DISAHKAN'|'DITOLAK', catatan}]`:
the DW's own dadakan of the last 14 days, newest first; `catatan` is HRD's note once decided, else the DW's own reason.

#### DW riwayat, upah, koreksi (#427 phase 4)

`GET /hris/me/dw-riwayat?bulan=YYYY-MM` (default this month, WIB; DW login, staff `403 bukan_dw`):
`{bulan, ringkasan: {shift, hadir, telat, alfa, belum, lupa_pulang, dadakan}, rows}`, rows newest first. A row is a `DISETUJUI` assignment of the month
`{ajuan_id, tgl, mulai, selesai, divisi, posisi, hadir: ''|'HADIR'|'TELAT'|'ALFA', hadir_sumber: 'ABSEN'|'MANUAL'|'', absen: {masuk, pulang, lupa_pulang}|null,
dadakan, status_dadakan: 'MENUNGGU'|'DISAHKAN'|'DITOLAK'|null, koreksi: {id, jenis, status}|null, boleh_koreksi}` or a dadakan day no assignment holds
(`ajuan_id: null`, `mulai/selesai/divisi/posisi: ''`, `hadir: ''`, `boleh_koreksi: false`). `dadakan` is true when the shift came from a validated dadakan
(`status_dadakan: 'DISAHKAN'`). `belum` counts empty `hadir` up to today. `koreksi` is the open request of that shift, else the latest.
`boleh_koreksi`: within `koreksiMaksHari` (default 7) days back and not in the future, no open request, week not `LUNAS`, and a jenis the rules allow.

`GET /hris/me/dw-upah?minggu=YYYY-MM-DD` (any date; default this week; Monday..Sunday like the HR "Upah harian" screen):
`{minggu: {dari, sampai}, total, shift_dibayar, rincian: [{ajuan_id, tgl, divisi, posisi, mulai, selesai, jam, tarif, tambahan, jumlah, hadir, dibayar}], status_bayar: 'BELUM'|'LUNAS', catatan_bayar: string|null}`.
Computed by `HrisUpahHarianService::upahSaya`, the same code path as `GET /hris/upah-harian/minggu` filtered to this DW (flat per shift, Telat paid, Alfa unpaid, a shift with
empty hadir is counted). `LUNAS` is the transfer mark of the DW's destination account for that Monday; `catatan_bayar` is "Ditransfer YYYY-MM-DD". No bank details, nothing of other DW.

`POST /hris/me/dw-koreksi` `{ajuan_id, jenis: 'HADIR'|'PULANG', jam_masuk (HADIR) | jam_pulang (PULANG): 'HH:MM', alasan}` -> `201` with the row below.
`HADIR` is allowed while `hadir` is `ALFA` or empty; `PULANG` while the shift has a MASUK (to fix a forgotten or wrong clock-out). Errors: `404 not_found` (unknown or another DW's shift),
`422 terlalu_lama` / `tanggal_masa_depan` (window = `koreksiMaksHari`), `422 minggu_lunas`, `422 tidak_perlu_koreksi`, `422 belum_masuk`, `422 validation_failed`, `409 koreksi_sudah_ada` (one open request per shift).
`GET /hris/me/dw-koreksi` -> `[{id, ajuan_id, tgl, jenis, jam_masuk, jam_pulang, alasan, status: 'MENUNGGU'|'DISETUJUI'|'DITOLAK'|'DIBATALKAN', catatan_hrd, dibuat (ms)}]`, newest first (max 100).
`POST /hris/me/dw-koreksi/{id}/batal` while `MENUNGGU` (else `422 sudah_final`; someone else's id `404`).

HRD (DW module HRD or HRIS HR; heads and DW tokens `403 forbidden`/`dw_tidak_berhak`): `GET /hris/dw/koreksi?status=MENUNGGU|SEMUA` (SEMUA = last 62 days) ->
`[{id, dw_id, nama, hp, ajuan_id, tgl, ajuan: {mulai, selesai, divisi, posisi, hadir, hadir_nota, hadir_sumber, absen}|null, jenis, jam_masuk, jam_pulang, alasan, status, catatan_hrd, diputus_oleh, dibuat}]`.
`POST /hris/dw/koreksi/{id}/putus` `{keputusan: 'SETUJU'|'TOLAK', catatan}` (`catatan` required on TOLAK) answers the same row. `SETUJU`:
- `HADIR`: `hadir = HADIR`, `hadir_oleh` = the HRD's name, `hadir_nota` "Koreksi: masuk HH:MM" (so `hadir_sumber` is `MANUAL` and `hris:dw-kehadiran` never touches it again) and a `VALID` MASUK punch
  (`info.koreksi`, `diputus_oleh`, `nota`; the staff koreksi pattern). `422 tidak_perlu_koreksi` if hadir became HADIR/TELAT meanwhile.
- `PULANG`: a `VALID` PULANG punch is created, or the existing PULANG of that shift is replaced in place; `lupa_pulang` is removed from the MASUK `info`. `422 belum_masuk` without a MASUK.
- `422 minggu_lunas` if the week was marked `LUNAS` meanwhile (reject instead); `409 already_decided` for the opposite verdict (same verdict again is idempotent); audit `dw_koreksi_diajukan|dibatalkan|disetujui|ditolak`.
Storage (no migration): rows of `hris_koreksi_absen` with `user_id = dw:<dwId>`: `arah` MASUK = jenis HADIR, PULANG = jenis PULANG, `jam` = the requested time, `blok` = the shift's order within its day,
`idempotency_key = dwk:<ajuan_id>:<base36 ms>`. Every staff list, head queue, payroll prerequisite and the `koreksi` Kotak keputusan count excludes them; the staff decision routes answer `404` for them.

The `hris:dw-kehadiran` job is unchanged: it still skips a day that has an unlinked punch (no ALFA), and once `sahkan` links the punches
the assignment has a MASUK, so it is never ALFA; a linked MASUK with no PULANG is flagged `lupa_pulang` like any other.

Command: `php artisan hris:dw-kehadiran` (every 5 minutes, Asia/Jakarta, `withoutOverlapping`; `--cek` prints
what it would do and writes nothing). Does nothing while `absenDw.mulai` is empty. For `DISETUJUI` assignments with
`tgl >= absenDw.mulai` (and at most 14 days back), in an active divisi, of a DW with an `aktif` HRIS login, whose
shift end plus `pulangLewatMenit` has passed:
- `hadir` empty, never touched by a person (`hadir_oleh` empty) and no VALID/MENUNGGU MASUK for that assignment
  (nor an unlinked MASUK that day) → `hadir = ALFA`, `hadir_oleh = ABSEN`, `hadir_nota = "Tidak absen masuk"`.
  A later approved MASUK turns an `ABSEN` ALFA into HADIR/TELAT.
- a MASUK with no PULANG → the MASUK ketukan gets `info.lupa_pulang = true` (shown as `absen.lupa_pulang` until a PULANG exists). `hadir` is untouched, the DW stays paid.

Idempotent; never touches a manual `hadir`.

`POST /hris/lamaran/{id}/konversi` for a `PEKERJA_HARIAN` lamaran adds `akun` (`{baru, principal_id, login, pin, aktif}`,
only in the call that creates the login, else `null`) and `akun_galat` when the login failed.

Command: `php artisan hris:dw-akun` (dry run, prints the plan) and `--jalankan` (creates logins for active DW
without one and prints login + PIN once). `--sinkron-status` does only the status sync (never creates a login
or PIN). Idempotent. It is not scheduled: the request-time check above already enforces DW status.

## Impor roster Talenta

Hanya Admin Modul HRIS (termasuk Superadmin) dan Kepala Divisi yang dapat memakai alur ini.
File XLSX maksimal 12 MiB dan 5.000 sel sumber berisi shift. Importer membaca lembar `Schedule` dan `Shift`, menolak formula,
header/ID/tanggal duplikat atau format sel yang tidak sesuai, dan tidak menjalankan macro.
Berkas asli tidak disimpan; journal hanya menyimpan baris normalisasi minimum untuk preview.

| Method | Path | Body | Hasil |
|---|---|---|---|
| POST | `/hris/kelola/roster-impor/preview` | multipart `berkas` (.xlsx) | `PreviewRosterTalenta` di bawah. Seluruh baris sumber yang punya data tetap dikirim walau User belum cocok, supaya Admin Modul dapat memetakan atau mengecualikannya. `opsi.sumber_shift` diambil dari seluruh file, termasuk saat belum ada karyawan yang cocok. Kepala hanya menerima pilihan User dengan `allowed_dates[]` di Divisi dan tanggal yang menjadi kewenangannya. |
| PUT | `/hris/kelola/roster-impor/{id}/pemetaan` | `{karyawan?: {talentaId: userId}, shift?: {kodeTalenta: kodeShift}, pilihan?: {talentaId\|tanggal: KEEP\|REPLACE\|EXCLUDE}, kecualikan?: [talentaId], versi_pemetaan?: {"SHIFT\|M": 2}}` | Menerima perubahan parsial: properti yang tidak dikirim mempertahankan draft sebelumnya. Membalas seluruh `PreviewRosterTalenta` yang sudah dibangun ulang dengan `versi` dan `token` baru. `EXCLUDE` berlaku untuk satu sel sumber walau sel itu diblokir; `kecualikan` mengecualikan satu baris penuh. Mapping bersama memakai versi, termasuk `0` untuk mapping yang belum pernah ada, agar sisipan serentak menjadi `409 mapping_conflict`. |
| POST | `/hris/kelola/roster-impor/{id}/impor` | `{token, operation_id}` (`operation_id` harus sama dengan `id`) | `{id,status:"APPLIED"\|"NO_CHANGES",jumlah_sel,simpan_id,idempotent}`. Semua sel diverifikasi ulang sebelum tulis. `NO_CHANGES` tidak membuat Simpan atau event. |
| GET | `/hris/kelola/roster-impor?page=1&per_page=20` | — | Riwayat berpaginasi. Admin Modul HRIS/Superadmin melihat semua batch; Kepala hanya melihat batch yang dibuatnya atau punya sel dalam Divisinya. `{data:[...],meta:{page,per_page,total}}`. |
| GET | `/hris/kelola/roster-impor/{id}` | — | Pemilik dapat memulihkan preview `PREVIEW` secara utuh, termasuk opsi, mapping, sumber sel dan token terkini. Untuk status `APPLYING`, hanya pemilik menerima `can_recover:true` dan `recovery:{token,operation_id}` dari jurnal durable; Admin/Kepala lain menerima `can_recover:false,recovery:null`. Pemulihan tetap melewati otorisasi pemilik, operasi, token, dan pemeriksaan marker sebelum penulisan. Status `NEEDS_REVIEW`/`UNDOING` tidak bisa dilanjutkan otomatis; GET tidak mengubah status. Admin melihat semua batch; Kepala lain hanya melihat header dan sel dalam Divisi yang dipimpinnya. |
| POST | `/hris/kelola/roster-impor/{id}/batal` | — | Membatalkan semua sel secara atomik pada storage Jadwal; memberi `undo_simpan_id` baru dan mempertahankan receipt impor asli. `UNDONE` idempoten; `409 undo_needs_review` jika status/owner sel tidak lagi cocok. |

Setiap isu yang belum diselesaikan menghentikan seluruh commit. Karyawan dicocokkan dengan Talenta ID,
kemudian nama unik setelah spasi dirapikan dan huruf disamakan; konflik identitas butuh mapping manual.
Shift selalu perlu mapping eksplisit ke shift Jadwal yang sudah ada dengan jam sama; `d`/`NH` hanya
boleh dipetakan ke shift yang ditandai non-kerja. Sel kosong tidak mengubah Jadwal. Jadwal berbeda
mempertahankan nilai lama kecuali pilihan `REPLACE` eksplisit.

Tanggal lampau WIB, absensi, periode terkunci, pengajuan izin aktif, riwayat Divisi yang kosong/tidak
konsisten, serta perubahan sejak preview menghentikan sel terkait. Isu sel selalu menyimpan baris
sumbernya untuk ditinjau dan dapat diselesaikan dengan pemetaan, pilihan `EXCLUDE`, atau pengecualian
baris. Impor memakai keanggotaan Divisi per tanggal dari `HrisPenempatanTanggal`; riwayat harus lengkap
dan berantai sampai nilai Divisi Karyawan saat ini. Kepala hanya memperoleh kandidat User dan tanggal
yang diizinkan; data sel dari Divisi lain tidak dikirim. `kru[]` pada GET roster memuat `allowed_dates[]`
yang dipakai API untuk membatasi sel lintas perpindahan Divisi.

Pada commit, API mengunci dan memeriksa ulang status User, keanggotaan Divisi per tanggal, definisi
shift (aktif, jam, hari kerja/libur, dan Divisi yang diizinkan), absensi, pengajuan, periode, dan
fingerprint Jadwal di dalam alur tulis. Jadwal pada `core` dan receipt impor berada dalam satu transaksi.
Jika Jadwal masih di database lama, ia dan jurnal `core` adalah dua database: jurnal memakai saga
`APPLYING`/`NEEDS_REVIEW`, dan API tidak menjanjikan transaksi atomik lintas keduanya. Pemulihan hanya
mengesahkan semua sel bila marker operasi dan target masih cocok; perubahan yang tidak dapat dibuktikan
masuk `NEEDS_REVIEW`. Batal adalah semua-atau-tidak-sama-sekali di database Jadwal. Ia membuat
`undo_simpan_id` sendiri dan mempertahankan receipt asli, termasuk metadata auditor.
`operation_id` adalah ULID batch yang diterbitkan preview dan menjadi kunci idempotensi; ia tidak dapat
dipakai ulang untuk payload lain. Isu berbentuk objek `{kode, talenta_id?, tanggal?, pilihan?, default?, saat_ini?, target?}`;
untuk Kepala Divisi, isu di luar scope diringkas menjadi kode umum. Preview dan GET pemulihan memakai
struktur yang sama:

```json
{
  "id": "01j...", "status": "PREVIEW", "versi": 2, "token": "<sha256>",
  "tanggal_dari": "2026-12-01", "tanggal_sampai": "2026-12-31",
  "baris": 1, "sel": 0, "jumlah_isu": 1, "isu": [{"kode":"KARYAWAN_BELUM_DIPETAKAN","talenta_id":"T-0007","nama":"Dewi"}],
  "rows": [{
    "talenta_id": "T-0007", "nama": "Dewi", "user_id": null,
    "cells": [],
    "sumber_sel": [{"tanggal":"2026-12-01","shift_sumber":"M","mulai":"11:00","selesai":"21:00",
      "kosong":false,"status":"KARYAWAN_BELUM_DIPETAKAN","boleh_kecualikan":true}]
  }],
  "opsi": {"karyawan":[{"id":"u-example","nama":"Dewi","talenta_id":"T-0007",
    "allowed_dates":[{"tanggal":"2026-12-01","divisi":"bar"}]}],
    "sumber_shift":["M"],"shift":[{"kode":"M","nama":"MIDDLE","mulai":"11:00","selesai":"21:00","nonkerja":false}]},
  "pemetaan":{"karyawan":{},"shift":{},"pilihan":{},"kecualikan":[]},
  "pemetaan_tersimpan":{"karyawan":{},"shift":{}}, "versi_pemetaan":{"KARYAWAN|T-0007":0,"SHIFT|M":1}
}
```

`sumber_sel[]` adalah data sumber yang dipertahankan per tanggal; `status` menunjukkan kode isu,
`PERLU_PEMETAAN`, `TIDAK_DIPROSES`, `DIKECUALIKAN`, `DIPERTAHANKAN`, `TIDAK_BERUBAH`, `SIAP`, atau `KOSONG`. `cells[]` hanya sel yang benar-benar akan berubah, dan tidak menyertakan fingerprint
internal. `opsi.karyawan[].allowed_dates[]` adalah otorisasi per tanggal, bukan sekadar daftar kandidat.
PUT pemetaan membalas bentuk ini lagi, sehingga UI dapat menyimpan respons terakhir atau memanggil GET
untuk melanjutkan preview setelah navigasi.
Status `APPLYING` pada storage legacy dipulihkan hanya bila marker operasi dan target persis cocok;
`NEEDS_REVIEW` tidak pernah mencoba tulis ulang. `UNDOING` yang terputus tidak boleh diulang otomatis.

## Rekrutmen Fase 4: website karir

Rencana kerja bersama: `laksamana-hris/docs/superpowers/plans/2026-11-21-rekrutmen-fase-4.md`.
Website `laksamana-karir` hanya bicara ke API ini; ia tidak punya database. Kode: `HrisKarirService`
(publik), `HrisKarirUndanganService` (HR). Kontrak mesin: `openapi.json`, tag `karir` dan `hris`.

### Rute publik `/api/v1/karir` (tanpa login)

Amplop sama seperti rute lain. Semua jawaban `Cache-Control: no-store`; rute undangan juga
`Referrer-Policy: no-referrer`. CORS di path ini hanya untuk `laksamana.karir.origins`
(env `KARIR_ORIGINS`, bawaan `https://career.laksamanamuda.id,http://localhost:3005`); origin
`CORS_ALLOWED_ORIGINS` tidak berlaku di sini dan sebaliknya.

Lowongan publik = `status BUKA`, `terbit_at` terisi, dan `tutup_tgl` kosong atau belum lewat
hari ini (WIB), dicek di query (cron cPanel tidak bisa diandalkan).

| Method | Path | Perilaku |
|---|---|---|
| GET | `/karir/lowongan?q=&divisi=&jenis=&waktu=` | Hanya `tampil = WEBSITE`, dikelompokkan per divisi. `divisi`, `jenis`, `waktu` boleh berisi beberapa nilai dipisah koma (atau `divisi[]=`). Antar filter DAN, dalam satu filter ATAU. `q` mencocokkan posisi atau nama divisi. Divisi tanpa lowongan cocok tidak ikut. `filter` (opsi sidebar) dihitung dari semua lowongan publik, tidak menyempit oleh filter aktif. `instagram` dari setelan `karirInstagram`. `pool_dw` `{slug, posisi}` atau `null`: lowongan pekerja harian yang dipilih HR (setelan `karirPoolDw`) selama masih terbuka publik atau hanya-link dan belum lewat tanggal; `slug` adalah yang bisa dibuka (`{slug}-{kode_link}` bila `LINK`) |
| GET | `/karir/lowongan/{slug}` | `{slug}` untuk `tampil = WEBSITE`; `{slug}-{kode_link}` untuk lowongan terbit apa pun (wajib untuk `LINK`). Lowongan `TUTUP` atau lewat tanggal tetap dijawab dengan `terbuka: false`. Draf, tidak ada, atau `LINK` tanpa kode: `404 not_found` |
| GET | `/karir/persetujuan` | `{versi, rekrutmen, simpan, kontak_hr}` |
| POST | `/karir/lamaran` | multipart; lihat di bawah |
| POST | `/karir/status` | JSON atau form `{nomor_bukti, hp}`; lihat "Cek status lamaran" di bawah |
| GET | `/karir/undangan/{token}` | `{tujuan, nama_samar, hp_samar, lowongan, persetujuan}` |
| POST | `/karir/undangan/{token}` | multipart; lihat di bawah |

Bentuk lowongan publik dibuat `bentukLowonganPublik()` dan hanya memuat slug, posisi, jenis kerja,
divisi (kode, nama, ringkas, deskripsi), tentang peran, tanggung jawab, kualifikasi, waktu kerja,
usia minimal, tanggal tutup, waktu terbit, `terbuka`, `hanya_link`. Tidak pernah ada id internal,
biaya, jumlah, `kriteria`, `deskripsi` internal, atau hitungan pelamar. Teks tentang peran dan
kawan-kawan dikembalikan apa adanya; website yang mengubah baris `- ` menjadi butir dan baris kosong
menjadi paragraf.

**`POST /karir/lamaran`** (multipart/form-data): `slug`, `nama` (≤120), `hp` (08/62/+62, 8–15 digit),
`domisili` (≤120), `email?`, `pengalaman_lama` (wajib), `pengalaman?` (cerita bebas, ≤1000),
`kesiapan` (KARYAWAN, wajib) atau `ketersediaan_slot` (PEKERJA_HARIAN, wajib ≥1) dengan `ketersediaan?`
(catatan, ≤300), `cv?` (PDF atau foto, ≤5 MB), `setuju_rekrutmen` (`1`), `setuju_simpan` (`0`/`1`),
`versi_persetujuan`, `dari?`, `kunci` (16–64 karakter, `[A-Za-z0-9_-]`, sekali per formulir),
`situs` (honeypot, harus kosong), `mulai_ms` (ms epoch saat formulir dibuka). Urutan pemeriksaan:

1. `situs` terisi atau `mulai_ms` kurang dari 3 detik lalu: **201 palsu** dengan nomor bukti acak, tidak ada yang disimpan.
2. `kunci` sudah pernah dipakai: **200** dengan bukti lamaran yang sama (idempotensi; tabrakan dua kiriman bersamaan juga dijawab 200).
3. Lowongan tidak ada / draf / `LINK` tanpa kode: `404 not_found`; tutup atau lewat tanggal: `409 lowongan_tutup`.
4. Validasi: `422 validation_failed`, `error.details.fields = {nama: "…"}` satu pesan Indonesia per isian. CV dicek dari byte pertama berkas, bukan dari nama atau MIME: PDF (`%PDF`), JPEG, PNG, atau WEBP, selain itu "CV harus berupa PDF atau foto (JPG, PNG)."; di atas 5 MB: "Ukuran CV maksimal 5 MB. Simpan ulang dari Canva atau aplikasi lain dengan ukuran lebih kecil."
5. `versi_persetujuan` bukan versi aktif: `409 persetujuan_berubah`, `error.details` berisi `{versi, rekrutmen, simpan, kontak_hr}` yang baru.
6. Simpan: **201** `{nomor_bukti: "LM-7K3Q9X", posisi, waktu}`.

Pilihan sekali tap (butir 1 rencana `2026-11-21-karir-kemudahan.md`):

| Field | Nilai |
|---|---|
| `pengalaman_lama` | `BELUM` (Belum pernah), `KURANG_1` (Kurang dari 1 tahun), `SATU_TIGA` (1–3 tahun), `LEBIH_3` (Lebih dari 3 tahun). Wajib untuk LAMAR dan undangan LAMAR; opsional untuk LENGKAPI. Nilai lain: `422` di `details.fields.pengalaman_lama` |
| `kesiapan` | KARYAWAN, wajib: `SEGERA`, `SEMINGGU`, `DUA_MINGGU`, `BULAN_DEPAN`. Teks bebas lama (≤200) tetap diterima dan disimpan apa adanya, jadi klien lama tidak rusak. Tidak dipakai untuk PEKERJA_HARIAN |
| `ketersediaan_slot` | PEKERJA_HARIAN, wajib ≥1. Dikirim berulang (`ketersediaan_slot[]=SEN_PAGI`) atau satu string dipisah koma. Tiap nilai `{HARI}_{SHIFT}`, HARI ∈ `SEN SEL RAB KAM JUM SAB MIN`, SHIFT ∈ `PAGI SORE MALAM` (huruf besar-kecil bebas). Duplikat dibuang, urutan dirapikan (hari lalu shift). Nilai tak dikenal atau kosong: `422` di `details.fields.ketersediaan_slot`. Tidak dipakai untuk KARYAWAN |

`pengalaman` (cerita bebas) dan `ketersediaan` (catatan) opsional. Jawaban disimpan di
`hris_lamaran.formulir`: `pengalaman_lama`, `pengalaman` (bisa `null`), `domisili`, `email?`, lalu `kesiapan`
(KARYAWAN) atau `ketersediaan_slot` (array) dan `ketersediaan` (catatan, bisa `null`) (PEKERJA_HARIAN).
HR menampilkan label Indonesia dari kode; kode tak dikenal tampil apa adanya.

**CV foto.** Berkas diterima bila byte pertamanya PDF (`%PDF`), JPEG (`FF D8 FF`), PNG (`89 50 4E 47`),
atau WEBP (`RIFF....WEBP`), maksimal 5 MB. Disimpan privat (`hris-cv/`, `.bin`) dengan nama yang
ekstensinya disesuaikan dengan isi sebenarnya. Teks hanya diekstraksi dari PDF; foto `teks_cv = null` dan
lamaran tetap tersimpan. Pengecilan foto besar dilakukan website di browser.

Batas kiriman: 10 per jam per pemanggil (`429 terlalu_sering`); baca dan tautan undangan punya batas
per menit sendiri. Pemanggil dikenali dari alamat soket; `X-Forwarded-For` hanya dipercaya bila alamat
soket ada di `laksamana.karir.trusted_proxies` (env `KARIR_TRUSTED_PROXIES`, daftar IP/CIDR dipisah
koma). **Website memanggil lewat server Nuxt, jadi env ini wajib diisi dengan IP server itu**,
kalau tidak semua pelamar berbagi satu batas.

Jalur publik **selalu membuat Kandidat baru** dan tidak pernah mencari atau menyebut Kandidat lama.
Bila `hp_hash` sudah ada pada Kandidat lain, hanya `hris_lamaran.nomor_sama` yang menjadi `true`
(terlihat HR). Jalur `hp_sudah_ada` HR tidak dipakai. Lamaran: `sumber = WEBSITE`, tahap `PRASELEKSI` (daftar calon, di luar Pipeline; lewat undangan langsung `BARU`),
`asal` (dari `dari`), `formulir` (lihat di atas, plus `kontak_baru` / `lengkapi` bila ada), `kunci_kirim`, `nomor_bukti`. CV disimpan privat lewat `CvBerkas`;
ekstraksi teks yang gagal tidak menggagalkan lamaran. PDF dibaca paling lama sekitar 8 detik dan paling banyak
20 halaman (`PembacaPdf`); lewat dari batas waktu atau memori, `teks_cv = null`. Dua baris `hris_karir_persetujuan` (`REKRUTMEN` dan
`SIMPAN`) menyimpan salinan teks, versi, pilihan, `cv_sha256`, waktu server, dan `ip_hash` (HMAC, bukan
alamat).

Retensi: pelamar yang menjawab tidak pada "simpan data" (jawaban terakhirnya) ditandai `hapus_setelah`
sama dengan tanggal keputusan begitu tidak ada lamaran aktif, sehingga `hris:harian` menghapusnya pada
malam berikutnya. Yang setuju mengikuti `rekrutmenRetensiBulan`. Tidak ada cron baru.

**Undangan.** Token 32 byte acak (base64url), hanya hash SHA-256 yang disimpan. Jawaban `GET` dan
`POST` untuk token salah, terpakai, dicabut, lowongan tutup (LAMAR), atau lamaran hilang (LENGKAPI)
persis sama: `404 undangan_tidak_berlaku`. Membuka link, galat validasi, dan `persetujuan_berubah` tidak
menghabiskan undangan; undangan menjadi `TERPAKAI` dalam transaksi yang sama dengan penyimpanan.

- `LAMAR`: isian seperti `/karir/lamaran` tanpa `slug`, `nama`, `hp`; boleh `kontak_baru` (≤200, hanya masuk `formulir`). Membuat Lamaran baru untuk Kandidat dari token (`sumber WEBSITE`, `undangan_id`); data Kandidat tidak ditimpa. Sudah ada lamaran di lowongan itu: `409 lamaran_sudah_ada`. Kirim ulang dengan `kunci` yang sama sesudah terpakai dijawab 200 dengan bukti yang sama.
- `LENGKAPI`: `cv?`, `pengalaman_lama?`, `pengalaman?` (disimpan di `formulir.lengkapi`), persetujuan. CV menggantikan CV lama (berkasnya dihapus); `sumber`, tahap, dan data Kandidat tidak berubah. Lamaran tanpa `nomor_bukti` mendapat satu.

### Cek status lamaran

`POST /karir/status` (JSON atau form): `nomor_bukti` (huruf besar-kecil bebas, `LM-` boleh dihilangkan)
dan `hp` (format apa pun yang diterima `/karir/lamaran`). Cocok bila `nomor_bukti` ada dan `hp_hash`
Kandidat lamaran itu sama dengan hash `hp` yang dinormalisasi. Jawaban:

```json
{ "data": { "nomor_bukti": "LM-7K3Q9X", "posisi": "Barista", "dikirim": "2026-11-21T03:00:00Z",
            "status": "DITERIMA", "keterangan": "Lamaran sudah diterima HR dan menunggu ditinjau." } }
```

| `status` | Tahap | `keterangan` |
|---|---|---|
| `DITERIMA` | `PRASELEKSI`, `BARU` | Lamaran sudah diterima HR dan menunggu ditinjau. |
| `DIPROSES` | `DISARING`, `INTERVIEW`, `DITAWARI` | Lamaranmu sedang diproses. HR akan menghubungi lewat WhatsApp. |
| `SELESAI` | `DITERIMA`, `DITOLAK`, `MUNDUR` | Proses seleksi untuk lamaran ini sudah selesai. Terima kasih sudah melamar. |

Tidak pernah mengungkap ditolak atau diterima, nama, atau catatan HR. Semua kegagalan (nomor bukti tidak
ada, nomor salah, isian kosong atau rusak) dijawab sama: `404 tidak_ditemukan`, "Nomor bukti atau nomor
WhatsApp tidak cocok." Pembatas: `karir-undangan` (30 per menit per pemanggil) ditambah 10 percobaan
**gagal** per jam per pemanggil (counter terpisah; yang berhasil tidak dihitung). Kelebihan:
`429 terlalu_sering`, termasuk untuk jawaban yang benar sampai jam berikutnya. Header `no-store` dan
`Referrer-Policy: no-referrer`.

### Rute HR (login, HR atau superadmin)

| Method | Path | Perilaku |
|---|---|---|
| PATCH | `/hris/lowongan/{id}` | Draf: semua isian. `BUKA`: hanya `tentang_peran`, `tanggung_jawab`, `kualifikasi_publik`, `waktu_kerja` (subset `PAGI SORE MALAM BERGANTIAN`), `usia_min` (15–70 atau null), `tampil`, `tutup_tgl`, `deskripsi`, `kriteria`, `syarat_wajib` (satu per baris, hanya HR); nilai berbeda untuk `posisi`/`jumlah`/`biaya_per_orang` memberi `422`. Audit `lowongan_publik_diubah` memuat daftar kunci yang berubah. `TUTUP`: `422`. Lowongan `BUKA` lama tanpa `slug` mendapat slug dan kode saat disimpan |
| POST | `/hris/lowongan/{id}/terbit` | Tambah `tampil` (`WEBSITE` bawaan, atau `LINK`). Membuat `slug` (dari posisi; `barista`, `barista-2` bila bentrok; tidak berubah lagi) dan `kode_link` (8 karakter) |
| PATCH | `/hris/kelola/divisi/{id}` | Tambah `karir_ringkas` (≤200) dan `karir_deskripsi` (≤5000); bentuk divisi memuat keduanya |
| GET | `/hris/karir/undangan?kandidat_id=&lamaran_id=` | Daftar `{id, tujuan, kandidat_id, lowongan_id, lowongan_posisi, lamaran_id, status, dibuat_oleh, created_at, terpakai_at, dicabut_at}` (waktu dalam ms) |
| POST | `/hris/karir/undangan` | `{tujuan, kandidat_id, lowongan_id?\|lamaran_id?}`. LAMAR butuh lowongan yang sedang terbuka (`409 lowongan_tutup`) dan kandidat belum melamar di sana (`409 lamaran_sudah_ada`); LENGKAPI butuh lamaran milik kandidat itu. Mencabut undangan `MENUNGGU` lain untuk pasangan yang sama. Jawaban `201` memuat `url` dan `wa_url` **sekali ini saja** |
| POST | `/hris/karir/undangan/{id}/cabut` | `DICABUT`; yang bukan `MENUNGGU`: `409 undangan_tidak_menunggu` |

`bentukLowongan` (HR) bertambah: `slug`, `kode_link`, `tampil`, `tentang_peran`, `tanggung_jawab`,
`kualifikasi_publik`, `waktu_kerja`, `usia_min`, `url_publik` (`{KARIR_URL}/lowongan/{slug}`, atau
`…/{slug}-{kode_link}` bila `LINK`; `null` sebelum terbit). `KARIR_URL` (`laksamana.karir.url`) bawaan
`https://career.laksamanamuda.id`. `bentukLowongan` juga memuat `menunggu` (calon yang masih di Daftar Calon) dan `asal_hitung`: objek `{"<asal>": jumlah}` dari
lamaran `sumber = WEBSITE` lowongan itu (`asal` kosong dihitung sebagai `"langsung"`; tanpa pelamar
website jadi `{}`), satu query terkelompok untuk seluruh daftar. Lamaran (daftar: `asal`, `nomor_sama`; detail dan ringkasan
kandidat: `asal`, `undangan_id`, `formulir`, `nomor_sama`, `nomor_bukti`, `cv_jenis`; detail juga
`persetujuan` berisi `{jenis, versi, setuju, waktu}`). `cv_jenis` = `PDF` | `GAMBAR` | `null` (tanpa CV,
atau DOCX/TXT unggahan HR), dibaca dari isi berkas. `GET /hris/lamaran/{id}/cv` mengirim `Content-Type`
sesuai jenis berkas dan `Content-Disposition: inline` untuk PDF dan foto; jenis lain tetap unduhan.

Setelan baru di `/hris/settings` (semua HR boleh mengubah): `karirPersetujuan`
`{versi, rekrutmen, simpan}` (bawaan versi 1 dengan draf teks yang **belum dicek pengacara**; menyimpan
teks yang berbeda menaikkan `versi` otomatis, `versi` kiriman diabaikan), `karirKontakHr` (teks, bawaan
kosong), `karirInstagram` (`https://…` atau kosong, bawaan `https://instagram.com/laksamanamuda.id`),
`karirPoolDw` (id lowongan `PEKERJA_HARIAN` untuk pendaftaran pekerja harian kapan saja, atau `null`;
lowongan lain atau id tak dikenal: `422`. Objek `{lowongan_id}` diterima tetapi disimpan dan dibaca
sebagai id polos).

### Pemberitahuan lamaran baru

`perhatian[]` pada `GET /hris/me/today` (HR) menambah item `lamaran_website_baru`, "N lamaran baru dari website belum
ditinjau", layar `/kelola/rekrutmen/arsip`, bila ada lamaran `WEBSITE` tahap
`PRASELEKSI`. Item `lamaran_baru` yang lama (semua sumber, lowongan DRAF/BUKA) tetap. Ringkasan lewat WhatsApp
tidak dikerjakan (belum ada pengirim WA).

## Kelola Akses per halaman

A superadmin can close single HRIS pages for one login. A closure only hides the page in the HRIS app; endpoint authorisation (module, Lingkup) is unchanged. Everything not listed stays open. Stored without a table in `storage/app/private/hris/akses-halaman.json`.

| Method | Path | Auth | Notes |
|---|---|---|---|
| GET | `/hris/akses-halaman` | superadmin | `{userId: [path]}`; `{}` when nothing is closed. A Pekerja Harian login is `dw:<dwId>`. |
| PUT | `/hris/akses-halaman` | superadmin | `{userId, halaman, boleh}`; `halaman` is an app path such as `/kelola/payroll/run`. → `{userId, halamanDitutup}`. Unknown user → 404 `not_found`; not a path → 422. |

`GET /hris/me/today` adds `halamanDitutup: [path]` for the caller.
