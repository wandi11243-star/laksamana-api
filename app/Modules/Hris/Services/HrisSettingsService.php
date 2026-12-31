<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPengaturan;

/**
 * The hris_pengaturan key/value store. One row per key (nilai JSON,
 * berlaku_dari for history); reads merge stored rows over DEFAULTS.
 *
 * ⏳-marked decisions are NOT guessed here: anything the mentor has not
 * answered stays a setting with a documented default (TODO(mentor)).
 */
final class HrisSettingsService
{
    public const DEFAULTS = [
        'awalMenit' => 180,
        // akhirMenit was removed (P1-1): MASUK is [mulai - awalMenit,
        // selesai] and PULANG uses pulangLewatMenit; the Absensi module keeps
        // its own akhirMenit. PUT still accepts the key and ignores it,
        // because the old PWA sends it — see save().
        'toleransiTelat' => 5,
        // GPS fix accuracy ceiling: dalam_area needs 1 <= akurasi <= akurasiMaks (A13).
        'akurasiMaks' => 100,
        // PULANG later than target + this queues LUAR_SHIFT (A24).
        'pulangLewatMenit' => 180,
        // Work-duration target in minutes: per-person override, else the
        // shift snapshot (JADWAL first, BAWAAN), else the default (A22).
        // `orang` keys are User ids (validated as id-shaped strings, like `hr`).
        'durasiKerja' => ['default' => 540, 'orang' => []],
        'tanpaShiftBoleh' => false,
        // wajahWajib was removed (A18: the unenrolled always queue
        // WAJAH_KOSONG). PUT still accepts it and ignores it, because the
        // old PWA sends it — see save().
        // Per-model face thresholds (W4). The sface-2021dec-int8 default
        // follows the OpenCV SFace reference (similarity >= 0.363, distance
        // <= 0.637); HR may still override it in Kelola → Pengaturan, and
        // stored values always win over these defaults.
        'wajahAmbang' => [
            'default' => ['metric' => 'cosine', 'ambang' => 0.637],
            'sface-2021dec-int8' => ['metric' => 'cosine', 'ambang' => 0.637],
            // AuraFace v1 (face service since Dec 2026), see FaceMatcher::AMBANG_MODEL.
            'auraface-v1' => ['metric' => 'cosine', 'ambang' => 0.6],
        ],
        // Extra HR staff by legacy User id (module admins of hris are always HR).
        'hr' => [],
        // Finance staff by legacy User id: they examine a drafted payroll run
        // and open slips, but never draft, lock, or edit structures.
        'finance' => [],
        // Annual CUTI quota in days (TODO(mentor): per-contract rule, B7).
        'jatahCuti' => 12,
        // Team KPI input (templates + realisation) stays off until the mentor
        // confirms the items per Divisi (K1); reads always work.
        'kpiInputAktif' => false,
        // Perhatian thresholds (PWA "Perlu perhatian" box, computed on
        // GET /hris/me/today): minutes after shift start without MASUK,
        // and minutes after shift end with MASUK but no PULANG.
        'perhatianTelatMenit' => 15,
        'perhatianPulangMenit' => 60,
        // How many days back crew may file an attendance correction; older
        // dates go through HR. Never past a locked period either way.
        'koreksiMaksHari' => 7,
        'rosterHariMulai' => 20,
        // Monthly CUTI allotment and leave cash-out settings.
        'cutiBulananAktif' => false,
        'cutiBulananMulai' => '',
        'cutiHariPerBulan' => 1,
        'cutiPencairanAktif' => false,
        'cutiBatasTerbawa' => null,
        'rekrutmenPenyetuju' => [],
        // Bot accounts by legacy User id: their login may only screen applicants (BatasiAgenRekrutmen).
        'agenRekrutmen' => [],
        // Defaults copied from the company's real offering letter (owner, 2026-11-09).
        'rekrutmenSuratPenawaran' => [
            'perusahaan' => 'PT. LAKSAMANA MUDA BERSATU',
            'alamat' => 'Jalan Soekarno Hatta No.39, Labuh Baru Tim., Kec. Payung Sekaki, Kota Pekanbaru, Riau 28291',
            'kota' => 'Pekanbaru',
            'kode_surat' => 'OL/HRD/LMB', 'lampiran' => 'SOP & Aturan Perusahaan', 'perihal' => 'Surat Penawaran Kerja',
            'pembuka' => 'Sehubungan dengan proses rekrutmen yang telah dilaksanakan, yang melibatkan saudara sebagai kandidatnya, Kami dengan ini menyatakan bersedia menerima saudara sebagai karyawan melalui Surat Penawaran Kerja dengan rincian sebagai berikut :',
            'ketentuan' => [
                ['teks' => 'Gaji yang ditawarkan berbentuk gaji bersih _(Take-home pay)_.', 'sub' => []],
                ['teks' => 'Karyawan bersedia untuk dilakukan masa training selama 2 (dua) bulan.', 'sub' => []],
                ['teks' => 'Selama periode masa training, calon Pegawai dengan ini setuju bahwa akan dilakukan performance review secara berkala, dimana setelah melewati _performance review_ tersebut, calon pegawai akan :', 'sub' => [
                    'Diberikan kontrak kerja dengan durasi 1 (satu) tahun.',
                    'Tidak dilanjutkan, jika tidak memenuhi target dan indeks prestasi yang ditetapkan oleh Perusahaan.',
                ]],
                ['teks' => 'Karyawan akan mendapatkan tunjangan service charge setelah lulus masa training (Point diatur oleh perusahaan)', 'sub' => []],
                ['teks' => 'Pada saat kontrak selama 1 (satu) tahun, karyawan akan mendapatkan penyesuaian berupa gaji pokok dan tunjangan lainnya sesuai ketentuan perusahaan.', 'sub' => []],
                ['teks' => 'Ketentuan lainnya akan mengikuti Peraturan dan Tata Tertib Perusahaan yang berlaku.', 'sub' => []],
            ],
            'judul_sop' => 'STANDARD PROSEDUR SELAMA TRAINING',
            'sop' => [
                ['teks' => 'Upah dan tunjangan yang diberikan menyesuaikan dengan jumlah hari kerja karyawan.', 'sub' => []],
                ['teks' => 'Karyawan akan menjalani masa training selama 2 (dua) bulan sejak tanggal mulai bekerja. Pada minggu pertama masa training, akan diberlakukan sebagai masa **trial/unpaid training**.', 'sub' => []],
                ['teks' => 'Apabila Karyawan memutuskan untuk mengundurkan diri secara mendadak pada minggu pertama masa training tersebut, maka periode trial tersebut dikategorikan sebagai **unpaid training** dan Perusahaan tidak berkewajiban memberikan pembayaran upah maupun kompensasi dalam bentuk apapun atas periode tersebut.', 'sub' => []],
                ['teks' => 'Selanjutnya, apabila Karyawan melanjutkan masa training setelah minggu pertama dan seterusnya, maka Karyawan akan berhak memperoleh upah sesuai dengan ketentuan yang berlaku di Perusahaan, dihitung secara proporsional berdasarkan kehadiran dan hari kerja.', 'sub' => []],
                ['teks' => 'Waktu kerja PENERIMA KERJA adalah 6 hari kerja dalam seminggu dengan ketentuan shift perusahaan.', 'sub' => []],
                ['teks' => 'Karyawan bersedia bekerja melebihi waktu yang telah ditetapkan oleh Perusahaan. Jam Kerja dan Hari Kerja akan ditentukan oleh HR sesuai kebutuhan perusahaan.', 'sub' => []],
                ['teks' => 'Karyawan tidak diperbolehkan Alpha tanpa adanya keterangan, dan apabila terjadi maka karyawan dinyatakan gagal dalam proses training.', 'sub' => []],
                ['teks' => 'Karyawan sakit wajib memberikan surat keterangan sakit dari rumah sakit/klinik paling lama 2 hari terhitung saat karyawan sudah masuk.', 'sub' => []],
                ['teks' => 'Uang makan yang akan diberikan akan dibayarkan sesuai jumlah kehadiran, apabila karyawan izin maupun alpha, uang makan di hari tersebut tidak terhitung.', 'sub' => []],
                ['teks' => 'Karyawan wajib menyelesaikan masa training sesuai waktu yang telah disepakati, apabila Karyawan ingin mengundurkan diri, wajib memberitahukan 1 (satu) bulan sebelum tanggal pengunduran diri.', 'sub' => []],
                ['teks' => 'Karyawan bersedia untuk tidak diberikan sisa haknya jika resign tidak sesuai SOP yang telah ditetapkan.', 'sub' => []],
                ['teks' => 'Karyawan diwajibkan menjaga kerahasiaan perusahaan selama proses training.', 'sub' => []],
                ['teks' => 'Karyawan diwajibkan menjaga barang - barang yang ada di perusahaan, apabila barang rusak akibat kelalaian karyawan maka akan menjadi tanggung jawab yang merusakan.', 'sub' => []],
                ['teks' => 'Selama periode training maupun kontrak kerjasama, Perusahaan memiliki kewenangan untuk memutus kontrak training sebelum masa training maupun kontrak kerjasama berakhir dengan tanpa ada ganti rugi dalam bentuk apapun bila ternyata Karyawan melakukan tindakan-tindakan sebagai berikut :', 'sub' => [
                    'Karyawan melanggar ketentuan atau peraturan kerja yang berlaku di lingkungan PT. Laksamana Muda Bersatu',
                    'Karyawan secara sadar maupun tidak melakukan tindakan yang merugikan Perusahaan secara langsung maupun tidak langsung, baik material maupun immateril',
                    'Karyawan tidak mampu memenuhi standar pekerjaan  yang ditetapkan perusahaan',
                ]],
            ],
            'training_bulan' => 2, 'kontrak_bulan' => 12,
            'waktu_kerja' => '9 Jam Kerja - 6 (enam) Hari Kerja dalam seminggu',
            'waktu_libur' => '1 Hari dalam seminggu',
            'waktu_libur_kontrak' => '1 Hari dalam seminggu (Jadwal ditentukan oleh perusahaan)',
            'komponen_training' => ['Gaji Pokok', 'Uang Makan', 'Tunjangan Project'],
            'komponen_kontrak' => [['nama' => 'Gaji Pokok'], ['nama' => 'Uang Makan'], ['nama' => 'TJ Kesehatan'],
                ['nama' => 'Tj Project'], ['nama' => 'TJ Kerajinan (Voucher Makan)'],
                ['nama' => 'TJ Service Charge', 'teks' => '(Sesuai ketentuan perusahaan)']],
        ],
        'rekrutmenRetensiBulan' => 12,
        // Days a candidate may sit in each active stage, and days HR may take per request.
        'rekrutmenBatasHari' => ['BARU' => 1, 'DISARING' => 2, 'INTERVIEW' => 4, 'DITAWARI' => 3],
        'rekrutmenTargetHari' => 21,
        'rekrutmenTargetLevel' => ['CREW' => 14, 'STAFF' => 21, 'LEAD' => 30, 'MANAGER' => 45],
        'rekrutmenTargetBuffer' => [],
        'rekrutmenAlasanTolak' => ['Tidak sesuai kebutuhan', 'Kuota sudah penuh', 'Tidak bisa dihubungi', 'Tidak datang wawancara', 'Gaji/jadwal tidak cocok', 'Lainnya'],
        'rekrutmenTag' => ['Berpengalaman', 'Bisa shift malam', 'Panggil lagi'],
        'rekrutmenTemplatePesan' => [
            'panggil_wawancara' => 'Halo {nama}, terima kasih sudah melamar sebagai {posisi} di Laksamana Muda. Kami mengundang Anda wawancara pada {hari}, {tanggal} pukul {jam} di {lokasi}. {yang_dibawa}Mohon balas pesan ini untuk konfirmasi. Terima kasih.',
            'panggil_coba_kerja' => 'Halo {nama}, kami mengajak Anda coba kerja sebagai {posisi} pada {hari}, {tanggal} pukul {jam} di {lokasi}. {yang_dibawa}Mohon balas untuk konfirmasi. Terima kasih.',
            'ubah_jadwal' => 'Halo {nama}, jadwal {jenis} Anda kami ubah menjadi {hari}, {tanggal} pukul {jam} di {lokasi}. Mohon balas untuk konfirmasi. Terima kasih.',
            'penawaran' => 'Halo {nama}, selamat! Kami menawarkan posisi {posisi} di Laksamana Muda dengan {gaji}, mulai {tanggal_mulai}. {catatan}Mohon balas apakah Anda menerima tawaran ini. Terima kasih.',
        ],
        'rekrutmenKriteriaNilai' => ['KARYAWAN' => ['Sikap', 'Komunikasi', 'Pengalaman', 'Kecocokan jadwal'], 'PEKERJA_HARIAN' => ['Kecepatan', 'Kerapian', 'Sikap']],
        'rekrutmenLokasiWawancara' => '',
        // Public career website (Phase 4). Draft consent wording, not yet checked by a lawyer (owner, 2026-11-21):
        // HR edits it in Pengaturan and saving different text raises `versi` (see cleanKarirPersetujuan).
        'karirPersetujuan' => [
            'versi' => 1,
            'rekrutmen' => 'Saya menyetujui Laksamana Muda memproses data pribadi yang saya isi pada formulir ini (nama, nomor WhatsApp, domisili, email, pengalaman, dan CV) untuk keperluan seleksi lowongan yang saya lamar. Data saya hanya dapat dilihat oleh tim HR dan pihak yang terlibat dalam seleksi. Saya dapat meminta penarikan persetujuan atau penghapusan data saya melalui kontak HR yang tertera di halaman ini.',
            'simpan' => 'Saya menyetujui Laksamana Muda menyimpan data dan CV saya setelah proses lamaran ini selesai, supaya saya dapat dihubungi untuk lowongan berikutnya. Persetujuan ini pilihan. Bila tidak dicentang, data saya dihapus setelah lamaran ini diputuskan.',
        ],
        'karirKontakHr' => '',
        'karirInstagram' => 'https://instagram.com/laksamanamuda.id',
        // id of the Pekerja Harian vacancy that takes sign-ups at any time (the "daftar jadi pekerja harian" card), or null.
        'karirPoolDw' => null,
        // Pekerja Harian (DW) punching on their own phone (#427 phase 2).
        // Off while `mulai` is empty. From `mulai` (WIB date) a DW may punch,
        // and the automatic attendance/ALFA job starts counting; `divisi`
        // limits it to those divisions of the DW assignment (empty = all).
        'absenDw' => ['mulai' => '', 'divisi' => []],
    ];

    /** Merged settings, memoized per instance (one query per request, not per row). */
    private ?array $memo = null;

    /** The merged settings map (stored rows over defaults). */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $out = self::DEFAULTS;
        foreach (HrisPengaturan::query()->get(['kunci', 'nilai']) as $row) {
            if (array_key_exists($row->kunci, $out)) {
                $out[$row->kunci] = $row->nilai ?? $out[$row->kunci];
            }
        }

        return $this->memo = $out;
    }

    /** Drop the memoized map (after an out-of-band write). */
    public function lupakan(): void
    {
        $this->memo = null;
    }

    public function get(string $key, mixed $fallback = null): mixed
    {
        $all = $this->all();

        return $all[$key] ?? $fallback;
    }

    /**
     * Save a partial map. Unknown keys are refused (a typo must not create a
     * dead setting); out-of-range values are refused with the legacy tone.
     */
    public function save(array $input): array
    {
        $bersih = [];
        foreach ($input as $k => $v) {
            if ($k === 'wajahWajib' || $k === 'akhirMenit') {
                // Removed settings: the old PWA still sends them, so they
                // are accepted and ignored instead of refused as unknown.
                // Stored akhirMenit rows are left untouched (never deleted)
                // and no longer surface in reads (not in DEFAULTS).
                continue;
            }
            if (! array_key_exists($k, self::DEFAULTS)) {
                throw new HrisError('validation_failed', "Pengaturan tidak dikenal: {$k}.", 422);
            }
            $bersih[$k] = $this->clean($k, $v);
        }
        $effective = array_merge($this->all(), $bersih);
        if ($effective['cutiBulananAktif'] && ($effective['cutiBulananMulai'] === '' || ! preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', (string) $effective['cutiBulananMulai']))) {
            throw new HrisError('validation_failed', 'Bulan mulai cuti bulanan wajib diisi (format YYYY-MM) saat cuti bulanan aktif.', 422);
        }
        if ($effective['cutiPencairanAktif'] && $effective['cutiBatasTerbawa'] === null) {
            throw new HrisError('validation_failed', 'Batas sisa cuti terbawa wajib diisi saat pencairan cuti aktif.', 422);
        }
        $today = PunchRules::tglWib(PunchRules::ms());
        foreach ($bersih as $k => $v) {
            HrisPengaturan::query()->updateOrCreate(['kunci' => $k], ['nilai' => $v, 'berlaku_dari' => $today]);
        }
        $this->memo = null;

        return $this->all();
    }

    private function clean(string $k, mixed $v): mixed
    {
        $int = fn (mixed $x, int $min, int $max, string $nama): int => $this->cleanInt($x, $min, $max, $nama);

        return match ($k) {
            'awalMenit' => $int($v, 0, 720, $k),
            'toleransiTelat' => $int($v, 0, 120, $k),
            'akurasiMaks' => $int($v, 10, 1000, $k),
            'pulangLewatMenit' => $int($v, 0, 720, $k),
            'durasiKerja' => $this->cleanDurasi($v),
            'tanpaShiftBoleh', 'kpiInputAktif', 'cutiBulananAktif', 'cutiPencairanAktif' => $this->cleanBool($v, $k),
            'wajahAmbang' => $this->cleanAmbang($v),
            'hr' => $this->cleanHr($v),
            'rekrutmenPenyetuju', 'agenRekrutmen' => $this->cleanIds($v, $k),
            'rekrutmenRetensiBulan' => $int($v, 1, 60, $k),
            'rekrutmenTargetHari' => $int($v, 1, 365, $k),
            'rekrutmenBatasHari' => $this->cleanBatasHari($v),
            'rekrutmenTargetLevel' => $this->cleanTargetLevel($v),
            'rekrutmenTargetBuffer' => $this->cleanTargetBuffer($v),
            'rekrutmenAlasanTolak', 'rekrutmenTag' => $this->cleanStringList($v, $k),
            'rekrutmenTemplatePesan' => $this->cleanTemplatePesan($v),
            'rekrutmenSuratPenawaran' => $this->cleanRekrutmenSurat($v),
            'rekrutmenKriteriaNilai' => $this->cleanKriteriaNilai($v),
            'rekrutmenLokasiWawancara' => $this->cleanText($v, $k, 190),
            'karirPersetujuan' => $this->cleanKarirPersetujuan($v),
            'karirKontakHr' => $this->cleanText($v, $k, 190),
            'karirInstagram' => $this->cleanKarirInstagram($v),
            'karirPoolDw' => $this->cleanKarirPoolDw($v),
            'finance' => $this->cleanIds($v, 'finance'),
            'jatahCuti' => $int($v, 0, 30, $k),
            'perhatianTelatMenit' => $int($v, 5, 240, $k),
            'perhatianPulangMenit' => $int($v, 5, 720, $k),
            'koreksiMaksHari' => $int($v, 1, 31, $k),
            'rosterHariMulai' => $int($v, 1, 28, $k),
            'cutiBulananMulai' => $this->cleanBulanMulai($v),
            'cutiHariPerBulan' => $int($v, 1, 3, $k),
            'cutiBatasTerbawa' => $this->cleanBatasTerbawa($v),
            'absenDw' => $this->cleanAbsenDw($v),
        };
    }

    private function cleanBatasHari(mixed $v): array
    {
        $tahap = HrisRekrutmenWaktu::TAHAP_BATAS;
        if (! is_array($v) || array_diff($tahap, array_keys($v)) !== []) {
            throw new HrisError('validation_failed', 'Batas hari wajib diisi untuk semua tahap.', 422);
        }
        $out = [];
        foreach ($tahap as $t) {
            $out[$t] = $this->cleanInt($v[$t], 1, 60, 'batas hari '.$t);
        }

        return $out;
    }

    /** Buffer stock target per position name; a target of 0 drops the position. */
    private function cleanTargetBuffer(mixed $v): array
    {
        if (! is_array($v) || count($v) > 100) {
            throw new HrisError('validation_failed', 'Target stok buffer tidak valid.', 422);
        }
        $out = [];
        foreach ($v as $posisi => $n) {
            $nama = trim((string) $posisi);
            if ($nama === '' || mb_strlen($nama) > 120) {
                throw new HrisError('validation_failed', 'Nama jabatan target stok tidak valid.', 422);
            }
            $angka = $this->cleanInt($n, 0, 50, 'target stok '.$nama);
            if ($angka > 0) {
                $out[$nama] = $angka;
            }
        }

        return $out;
    }

    private function cleanTargetLevel(mixed $v): array
    {
        $level = HrisRekrutmenWaktu::LEVEL;
        if (! is_array($v) || array_diff($level, array_keys($v)) !== []) {
            throw new HrisError('validation_failed', 'Target hari wajib diisi untuk semua level.', 422);
        }
        $out = [];
        foreach ($level as $l) {
            $out[$l] = $this->cleanInt($v[$l], 1, 365, 'target hari '.$l);
        }

        return $out;
    }

    private function cleanTemplatePesan(mixed $v): array
    {
        $allowedKeys = array_keys(self::DEFAULTS['rekrutmenTemplatePesan']);
        $placeholders = ['nama', 'posisi', 'hari', 'tanggal', 'jam', 'lokasi', 'yang_dibawa', 'jenis', 'gaji', 'tanggal_mulai', 'catatan'];
        if (! is_array($v) || array_diff($allowedKeys, array_keys($v)) !== []) {
            throw new HrisError('validation_failed', 'Semua template pesan rekrutmen wajib diisi.', 422);
        }
        $out = [];
        foreach ($allowedKeys as $key) {
            $text = $v[$key];
            if (! is_string($text) || mb_strlen($text) < 1 || mb_strlen($text) > 1000) {
                throw new HrisError('validation_failed', "Template {$key} harus 1–1000 huruf.", 422);
            }
            preg_match_all('/\{([^{}]+)\}/u', $text, $matches);
            $unknown = array_diff($matches[1], $placeholders);
            if ($unknown !== []) {
                throw new HrisError('validation_failed', 'Placeholder tidak dikenal: '.implode(', ', array_map(fn ($x) => '{'.$x.'}', $unknown)).'.', 422);
            }
            $out[$key] = $text;
        }

        return $out;
    }

    private function cleanRekrutmenSurat(mixed $v): array
    {
        $keys = array_keys(self::DEFAULTS['rekrutmenSuratPenawaran']);
        if (! is_array($v) || array_diff($keys, array_keys($v)) !== []) {
            throw new HrisError('validation_failed', 'Semua setelan surat penawaran wajib diisi.', 422);
        }
        $out = [];
        foreach ($keys as $key) {
            $value = $v[$key];
            if (in_array($key, ['training_bulan', 'kontrak_bulan'], true)) {
                $out[$key] = $this->cleanInt($value, 1, 24, $key);
            } elseif (in_array($key, ['ketentuan', 'sop'], true)) {
                $out[$key] = $this->cleanSuratButir($value, $key);
            } elseif ($key === 'komponen_training') {
                $out[$key] = $this->cleanSuratNamaList($value, $key);
            } elseif ($key === 'komponen_kontrak') {
                $out[$key] = $this->cleanSuratKomponen($value);
            } else {
                $max = in_array($key, ['perusahaan', 'kota', 'kode_surat', 'perihal', 'lampiran'], true) ? 190 : 1000;
                if (is_string($value) && preg_match('/\{[^{}]+\}/u', $value)) {
                    throw new HrisError('validation_failed', "Setelan {$key} tidak boleh memuat placeholder.", 422);
                }
                $out[$key] = $this->cleanText($value, $key, $max);
            }
        }

        return $out;
    }

    private function cleanSuratButir(mixed $value, string $key): array
    {
        if (! is_array($value) || count($value) < 1 || count($value) > 40) {
            throw new HrisError('validation_failed', "{$key} harus berisi 1–40 butir.", 422);
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_array($item) || ! is_string($item['teks'] ?? null) || mb_strlen(trim($item['teks'])) < 1 || mb_strlen($item['teks']) > 1000
                || ! is_array($item['sub'] ?? null) || count($item['sub']) > 10) {
                throw new HrisError('validation_failed', "Setiap butir {$key} harus berisi teks dan maksimal 10 subbutir.", 422);
            }
            $sub = [];
            foreach ($item['sub'] as $text) {
                if (! is_string($text) || mb_strlen($text) > 1000) {
                    throw new HrisError('validation_failed', "Subbutir {$key} maksimal 1000 huruf.", 422);
                }
                $sub[] = $text;
            }
            $out[] = ['teks' => trim($item['teks']), 'sub' => $sub];
        }

        return $out;
    }

    private function cleanSuratNamaList(mixed $value, string $key): array
    {
        if (! is_array($value) || count($value) < 1 || count($value) > 20) {
            throw new HrisError('validation_failed', "{$key} harus berisi 1–20 nama.", 422);
        }
        foreach ($value as $name) {
            if (! is_string($name) || mb_strlen(trim($name)) < 1 || mb_strlen($name) > 190) {
                throw new HrisError('validation_failed', "Nama {$key} harus 1–190 huruf.", 422);
            }
        }

        return array_map('trim', $value);
    }

    private function cleanSuratKomponen(mixed $value): array
    {
        if (! is_array($value) || count($value) < 1 || count($value) > 20) {
            throw new HrisError('validation_failed', 'komponen_kontrak harus berisi 1–20 butir.', 422);
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_array($item) || ! is_string($item['nama'] ?? null) || mb_strlen(trim($item['nama'])) < 1
                || mb_strlen($item['nama']) > 190 || (isset($item['teks']) && (! is_string($item['teks']) || mb_strlen($item['teks']) > 1000))) {
                throw new HrisError('validation_failed', 'Setiap komponen kontrak harus memiliki nama dan teks opsional.', 422);
            }
            $out[] = ['nama' => trim($item['nama']), 'teks' => $item['teks'] ?? null];
        }

        return $out;
    }

    private function cleanKriteriaNilai(mixed $v): array
    {
        if (! is_array($v) || array_diff(['KARYAWAN', 'PEKERJA_HARIAN'], array_keys($v)) !== []) {
            throw new HrisError('validation_failed', 'Kriteria nilai KARYAWAN dan PEKERJA_HARIAN wajib diisi.', 422);
        }
        $out = [];
        foreach (['KARYAWAN', 'PEKERJA_HARIAN'] as $jenis) {
            $items = $v[$jenis];
            if (! is_array($items) || count($items) < 3 || count($items) > 6) {
                throw new HrisError('validation_failed', "Kriteria {$jenis} harus berisi 3–6 butir.", 422);
            }
            $out[$jenis] = [];
            foreach ($items as $item) {
                if (! is_string($item) || mb_strlen(trim($item)) < 1 || mb_strlen(trim($item)) > 40) {
                    throw new HrisError('validation_failed', "Setiap kriteria {$jenis} harus 1–40 huruf.", 422);
                }
                $item = trim($item);
                if (in_array($item, $out[$jenis], true)) {
                    throw new HrisError('validation_failed', "Kriteria {$jenis} tidak boleh duplikat.", 422);
                }
                $out[$jenis][] = $item;
            }
        }

        return $out;
    }

    /**
     * Two consent texts. The version is never typed by HR: it goes up by one
     * when either text differs from the stored one, so every form already
     * open is refused (`persetujuan_berubah`) and re-shows the new wording.
     *
     * @return array{versi:int,rekrutmen:string,simpan:string}
     */
    private function cleanKarirPersetujuan(mixed $v): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'Pengaturan karirPersetujuan harus berisi teks rekrutmen dan teks simpan.', 422);
        }
        $teks = [];
        foreach (['rekrutmen' => 'rekrutmen', 'simpan' => 'simpan data'] as $key => $label) {
            $nilai = isset($v[$key]) && is_string($v[$key]) ? trim($v[$key]) : '';
            if ($nilai === '' || mb_strlen($nilai) > 4000) {
                throw new HrisError('validation_failed', "Teks persetujuan {$label} wajib diisi, maksimal 4000 huruf.", 422);
            }
            $teks[$key] = $nilai;
        }
        $lama = $this->all()['karirPersetujuan'];
        $versi = (int) ($lama['versi'] ?? 1);
        if (trim((string) ($lama['rekrutmen'] ?? '')) !== $teks['rekrutmen'] || trim((string) ($lama['simpan'] ?? '')) !== $teks['simpan']) {
            $versi++;
        }

        return ['versi' => $versi] + $teks;
    }

    /** A Lowongan id, or null for "no pool". `{lowongan_id}` is accepted too and stored as the bare id. */
    private function cleanKarirPoolDw(mixed $v): ?string
    {
        $id = is_array($v) ? ($v['lowongan_id'] ?? null) : $v;
        if ($id === null || (is_string($id) && trim($id) === '')) {
            return null;
        }
        if (! is_string($id) || mb_strlen($id) > 32) {
            throw new HrisError('validation_failed', 'Pengaturan karirPoolDw harus berisi id lowongan atau kosong.', 422);
        }
        $jenis = HrisLowongan::query()->whereKey(trim($id))->value('jenis_kerja');
        if ($jenis !== 'PEKERJA_HARIAN') {
            throw new HrisError('validation_failed', 'Pilih lowongan pekerja harian untuk pendaftaran pekerja harian.', 422);
        }

        return trim($id);
    }

    private function cleanKarirInstagram(mixed $v): string
    {
        $url = $this->cleanText($v, 'karirInstagram', 190);
        if ($url !== '' && preg_match('#^https?://\S+$#i', $url) !== 1) {
            throw new HrisError('validation_failed', 'Link Instagram harus diawali https://.', 422);
        }

        return $url;
    }

    private function cleanText(mixed $v, string $key, int $max): string
    {
        if (! is_string($v) || mb_strlen($v) > $max) {
            throw new HrisError('validation_failed', "Pengaturan {$key} maksimal {$max} huruf.", 422);
        }

        return trim($v);
    }

    private function cleanStringList(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new HrisError('validation_failed', "Pengaturan {$key} harus berupa daftar teks.", 422);
        }
        $items = [];
        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new HrisError('validation_failed', "Setiap nilai {$key} harus berupa teks.", 422);
            }
            $item = mb_substr(trim($item), 0, 64);
            if (! in_array($item, $items, true)) {
                $items[] = $item;
            }
        }
        if ($items === [] || count($items) > 50) {
            throw new HrisError('validation_failed', "Pengaturan {$key} harus berisi 1–50 nilai.", 422);
        }

        return $items;
    }

    private function cleanBulanMulai(mixed $v): string
    {
        if (! is_string($v)) {
            throw new HrisError('validation_failed', 'Pengaturan cutiBulananMulai harus format YYYY-MM.', 422);
        }
        $v = trim($v);
        if ($v !== '' && ! preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', $v)) {
            throw new HrisError('validation_failed', 'Pengaturan cutiBulananMulai harus format YYYY-MM.', 422);
        }

        return $v;
    }

    /** @return array{mulai:string,divisi:array<int,string>} */
    private function cleanAbsenDw(mixed $v): array
    {
        if (! is_array($v) || array_is_list($v) && $v !== []) {
            throw new HrisError('validation_failed', 'Pengaturan absenDw harus berupa objek {mulai, divisi}.', 422);
        }
        $mulai = $v['mulai'] ?? '';
        if (! is_string($mulai) || (trim($mulai) !== '' && PunchRules::tglValid(trim($mulai)) === '')) {
            throw new HrisError('validation_failed', 'Pengaturan absenDw.mulai harus tanggal YYYY-MM-DD atau kosong.', 422);
        }
        $divisi = $v['divisi'] ?? [];
        if (! is_array($divisi) || count($divisi) > 50) {
            throw new HrisError('validation_failed', 'Pengaturan absenDw.divisi harus berupa daftar maksimal 50 divisi.', 422);
        }
        $out = [];
        foreach ($divisi as $d) {
            if (! is_string($d) || trim($d) === '') {
                throw new HrisError('validation_failed', 'Setiap divisi pada absenDw.divisi harus berupa teks.', 422);
            }
            $d = mb_substr(trim($d), 0, 64);
            if (! in_array($d, $out, true)) {
                $out[] = $d;
            }
        }

        return ['mulai' => trim($mulai), 'divisi' => $out];
    }

    /**
     * The DW punching switch, normalised (a stored row may predate a key).
     *
     * @return array{mulai:string,divisi:array<int,string>}
     */
    public function absenDw(): array
    {
        $v = $this->all()['absenDw'] ?? [];
        $v = is_array($v) ? $v : [];
        $mulai = is_string($v['mulai'] ?? null) ? PunchRules::tglValid($v['mulai']) : '';
        $divisi = is_array($v['divisi'] ?? null) ? array_values(array_filter($v['divisi'], 'is_string')) : [];

        return ['mulai' => $mulai, 'divisi' => $divisi];
    }

    private function cleanBatasTerbawa(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_numeric($v) || (int) $v < 0 || (int) $v > 365) {
            throw new HrisError('validation_failed', 'Pengaturan cutiBatasTerbawa harus angka 0–365.', 422);
        }

        return (int) $v;
    }

    private function cleanInt(mixed $v, int $min, int $max, string $nama): int
    {
        if (! is_numeric($v) || (int) $v < $min || (int) $v > $max) {
            throw new HrisError('validation_failed', "Pengaturan {$nama} harus angka {$min}–{$max}.", 422);
        }

        return (int) $v;
    }

    private function cleanBool(mixed $v, string $nama): bool
    {
        if (! is_bool($v)) {
            throw new HrisError('validation_failed', "Pengaturan {$nama} harus boolean.", 422);
        }

        return $v;
    }

    /** @return array{default:int,orang:array<string,int>} */
    private function cleanDurasi(mixed $v): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'Pengaturan durasiKerja harus objek {default, orang}.', 422);
        }
        $def = $v['default'] ?? 540;
        if (! is_numeric($def) || (int) $def < 60 || (int) $def > 1440) {
            throw new HrisError('validation_failed', 'Pengaturan durasiKerja.default harus angka 60–1440.', 422);
        }
        $orang = $v['orang'] ?? [];
        if (! is_array($orang)) {
            throw new HrisError('validation_failed', 'Pengaturan durasiKerja.orang harus objek id User ke menit.', 422);
        }
        $out = [];
        foreach ($orang as $id => $m) {
            $id = trim((string) $id);
            if ($id === '' || strlen($id) > 64) {
                throw new HrisError('validation_failed', 'Pengaturan durasiKerja.orang memakai id User yang valid.', 422);
            }
            if (! is_numeric($m) || (int) $m < 60 || (int) $m > 1440) {
                throw new HrisError('validation_failed', "Pengaturan durasiKerja.orang[{$id}] harus angka 60–1440.", 422);
            }
            $out[$id] = (int) $m;
        }

        return ['default' => (int) $def, 'orang' => $out];
    }

    /** @return array<string,array{metric:string,ambang:float}> */
    private function cleanAmbang(mixed $v): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'Pengaturan wajahAmbang harus objek per model.', 422);
        }
        $out = [];
        foreach ($v as $model => $d) {
            $model = trim((string) $model);
            if ($model === '' || ! is_array($d)) {
                throw new HrisError('validation_failed', 'Pengaturan wajahAmbang harus objek per model.', 422);
            }
            $metric = ($d['metric'] ?? 'cosine') === 'euclidean' ? 'euclidean' : 'cosine';
            $ambang = (float) ($d['ambang'] ?? -1);
            if ($ambang <= 0 || $ambang > 4) {
                throw new HrisError('validation_failed', "Ambang wajah model {$model} harus > 0 dan ≤ 4.", 422);
            }
            $out[$model] = ['metric' => $metric, 'ambang' => $ambang];
        }
        if ($out === []) {
            throw new HrisError('validation_failed', 'Pengaturan wajahAmbang tidak boleh kosong.', 422);
        }

        return $out;
    }

    /** @return array<int,string> */
    private function cleanHr(mixed $v): array
    {
        return $this->cleanIds($v, 'hr');
    }

    /** @return array<int,string> */
    private function cleanIds(mixed $v, string $nama): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', "Pengaturan {$nama} harus daftar id User.", 422);
        }
        $out = [];
        foreach ($v as $id) {
            $id = trim((string) $id);
            if ($id !== '' && ! in_array($id, $out, true)) {
                $out[] = mb_substr($id, 0, 64);
            }
        }

        return $out;
    }
}
