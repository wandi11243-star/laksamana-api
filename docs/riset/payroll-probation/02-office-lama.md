# Legacy: gaji + probation di Office lama (read-only research)

Tanggal: 30 Okt 2026. Sumber: `laksamana-office/` (hanya dibaca) + brief/kuesioner payroll di root workspace.

## 1. Modul HR yang relevan (pemetaan)

| Lapisan | Path | Peran terkait gaji/probation |
|---|---|---|
| Frontend HR (PeopleOS) | `laksamana-office/deploy/hr/index.html` | Profil kru: hanya tanggal `probationEnd` + `contractEnd`; kalender pengingat. TIDAK ada field gaji. |
| Backend HR | `laksamana-office/hr-mysql/api.php`, `lib_hr_mysql.php`, `schema.sql` (333 baris) | `employees` HANYA: id, nama, jabatan, div_id, tingkat, app_role, join_date, status + `data` JSON (pin, phone, email, birthDate). TIDAK ada kolom gaji/payroll/probation-salary. TIDAK ada tabel payroll apa pun. |
| SSO + data kepegawaian | `laksamana-office/account-mysql/api.php`, `lib_account_mysql.php:59-114` (`kolom_hr()`), tabel `users` + 6 kolom HR | 6 kolom untuk ekspor Talenta: `branch, organization, jobPosition, jobLevel, employmentStatus, joinDate`. TIDAK ada gaji. |
| Jadwal/shift (ekspor Talenta) | `laksamana-office/deploy/jadwal/index.html:1964` (`HR_STATUS`), `:2176-2265`, `:6020` | Dropdown Employment Status + ekspor Excel ke Talenta. |
| Finance | `laksamana-office/finance-mysql/` | grep `gaji|payroll|probation|prorata` = NOL. Tidak ada biaya gaji di Office. |
| Deploy roster/akses | `laksamana-office/deploy/index.html:753-806, 2211-2301, 2533` | Form Talenta ID, 6 kolom kepegawaian, ekspor jadwal. |

## 2. Jawaban

### (a) Adakah konsep gaji probation ≠ gaji tetap di sistem lama?
**TIDAK ADA — fakta kode.** Tidak ada field/kolom/tabel/rumus gaji dalam bentuk apa pun di Office lama:
- `deploy/hr/index.html:2478`: *"Staff Performance menyimpan data performa. Dokumen administratif (KTP, NPWP, kontrak, **payroll**) tetap di **Talenta**. Jangan duplikasi data sensitif di sini."*
- `docs/performance-apps-script.gs:34-35`: *"(KTP, NPWP, kontrak, payroll) tetap di **Mekari Talenta**, jangan diduplikasi ke sini."*
- `hr-mysql/schema.sql`: 18 tabel (employees, kpi, attendance, okr, review, dst.) — nol tabel/kolom gaji.
- Penggajian berjalan **di Talenta** (fakta operasional, dikonfirmasi `payroll-build-brief.html` §1: *"Penggajian hari ini: **di Talenta**. HRIS kita belum punya apa pun soal gaji"*; langganan Talenta berakhir Maret 2027).
- Satu-satunya "gaji" di repo lama: `.gitignore:17-19` (PDF laporan CFO *"memuat neraca serta gaji — jangan pernah masuk repo"*) dan `deploy/help/panduan/investor.js:81` (peringatan berkas investor memuat gaji). Keduanya soal KERAHASIAAN, bukan fitur.

### (b) Bagaimana bulan transisi ditangani (prorata manual/otomatis/tidak ada)?
**TIDAK ADA — fakta kode.** Tidak ada rumus prorata di Office lama (grep `prorata` di seluruh `laksamana-office/` = nol; satu-satunya `prorata` muncul di brief/kuesioner sistem BARU sebagai hal yang masih diputuskan). Probation di sistem lama murni **pengingat tanggal**, tanpa efek ke uang:
- `deploy/hr/index.html:2574`: `if(e.probationEnd) out.push({date:e.probationEnd, title:'Probation selesai: '+e.name, kind:'Probation', cls:'warn'})` — hanya item kalender.
- `deploy/hr/index.html:2580`: *"kalender ini untuk agenda HR: training, meeting, event internal, ulang tahun, kontrak habis, probation selesai (2 terakhir otomatis dari profil kru)"*.
- Tidak ada status "sudah lulus probation → gaji berubah", tidak ada prorata hari kerja vs hari kalender, tidak ada lock periode payroll. Semua itu (prorata, dasar per jam 1/173, THR, TER/BPJS) adalah **keputusan terbuka sistem baru** — lihat `payroll-kuesioner-hr-finance.html` (aturan gaji diputus Des 2026) dan `payroll-build-brief.html` §5 (G1–G5, T1–T4 masih tanya).

### (c) Istilah/label field persis (untuk dipakai konsisten di sistem baru)
Disalin persis termasuk case (label UI Indonesia campur istilah Inggris; key JSON camelCase):

**Modul HR / PeopleOS** (`deploy/hr/index.html:2511-2529`):
- Label form: `Nama`, `Jabatan`, `Divisi`, `Level` (opsi: `Staff`, `Supervisor`, `Manager`, `C-Level`), `Akses aplikasi`, `Bergabung`, `Ulang tahun`, `Status` (opsi: `Aktif`, `Nonaktif`), **`Kontrak berakhir`**, **`Probation selesai`**, `Catatan`
- Key data: `name, role, divId, level, appRole, joinDate, birthDate, status, contractEnd, probationEnd, notes` (+ `phone, email`)
- Kalender: judul item `Probation selesai: <nama>` (`:2574`), `Kontrak habis: <nama>`; `kind:'Probation'`, note kontrak: `Putuskan perpanjang/evaluasi H-30` (`:2573`)

**Kepegawaian / Talenta** (`deploy/index.html:794-806`, `deploy/jadwal/index.html:1964`, `account-mysql/lib_account_mysql.php:73-82`):
- Label: `Talenta ID` (= Employee ID), `Branch`, `Organization`, `Job Position`, `Job Level`, **`Employment Status`**, `Join Date` ("6 kolom Talenta"), `Tanggal Masuk` (alias Join Date di form jadwal)
- Key: `talentaId, branch, organization, jobPosition, jobLevel, employmentStatus, joinDate`
- Nilai Employment Status: **`Contract`, `Probation`, `Permanent`** (urutan itu; ejaan harus sama persis dengan yang dikenali Talenta — `deploy/index.html:806`: *'"Contract", bukan "contract" atau "Kontrak"'*)
- Contoh: `HR_BRANCH = ['PT Laksamana Indonesia Nusantara']`, `HR_ORG = ['Office','FOH','Cashier','Kitchen','Bar']`, `HR_LEVEL = ['Staff','Karyawan']`

**Kata yang TIDAK ada di sistem lama** (jangan dikira warisan): `payrollprobation`, `gaji_probation`, `gajiProbation`, `prorata`, `salary` — semuanya nol hasil. Kalau spek baru memakai tabel `payrollprobation`, itu **konsep baru**, bukan porting.

## 3. Validasi: fakta vs kebiasaan vs tidak ditemukan

- **Fakta kode**: semua poin (a) dan (b) di atas + semua path/line. Probation = 1 field tanggal + 1 item kalender; tidak menyentuh uang.
- **Kebiasaan operasional (bukan kode)**: gaji dihitung & dibayar via Mekari Talenta; Office hanya menyimpan performa + tanggal pengingat + data ekspor jadwal. Besaran gaji probation vs tetap (apakah beda? siapa set manual?) **tidak tercatat di repo** — itu pengetahuan HR/finance + data di Talenta. Kuesioner baru (`payroll-kuesioner-hr-finance.html:137-138`) menyatakan aturan gaji diputus Des 2026 — artinya sampai saat riset ini pun kebiasaan Talenta-nya belum dituangkan tertulis.
- **Tidak ditemukan**: tabel `payrollprobation`; kolom gaji apa pun; rumus prorata; alur transisi probation→tetap; pembedaan gaji probation vs tetap; `grep '^#' CLAUDE.md` tidak punya seksi gaji/payroll/probation (seksi HR yang ada: §§157,171,178,180,185 soal kru/roster/DW/Talenta-ID, 19 Agu–Okt 2026).

## 4. Implikasi untuk sistem baru
Gaji probation, prorata bulan transisi, dan tabel `payrollprobation` adalah **desain baru tanpa preseden di Office lama** — label yang BISA diwarisi hanya nama field tanggal/status di §2(c). Nilai `Employment Status` (`Contract/Probation/Permanent`) dan label `Probation selesai` / `Kontrak berakhir` sebaiknya dipakai ulang apa adanya agar konsisten dengan ejaan Talenta yang sudah dikenal HR.
