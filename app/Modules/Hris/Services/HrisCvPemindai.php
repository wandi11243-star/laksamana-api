<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Scan CV (Dec 2026), rule-based and fully local: the CV text never leaves
 * this server and no model is involved. Two jobs:
 *
 * - kontak(): best-effort name, phone, email and city from the CV text, so HR
 *   types less. HR always confirms before anything is saved.
 * - cocok(): how many of the vacancy criteria show up in the CV text. It is a
 *   keyword check, not a judgement of the person, and it never moves a stage.
 */
final class HrisCvPemindai
{
    /** Words that carry no meaning on their own inside a criterion. */
    private const KATA_UMUM = ['dan', 'atau', 'yang', 'di', 'ke', 'dari', 'untuk', 'dengan', 'serta', 'min', 'minimal',
        'maksimal', 'maks', 'mampu', 'bisa', 'memiliki', 'punya', 'dalam', 'pada', 'sebagai', 'the', 'and', 'of', 'tahun'];

    /** Lines that look like a heading, never like a person's name. */
    private const BUKAN_NAMA = ['curriculum', 'vitae', 'resume', 'riwayat', 'hidup', 'data', 'pribadi', 'lamaran', 'surat',
        'profil', 'profile', 'cv', 'kontak', 'contact', 'alamat', 'address', 'pengalaman', 'pendidikan', 'tentang'];

    /**
     * Reads one uploaded CV and stores nothing. Photos and scanned PDFs have no
     * text to read, so those come back empty with the reason.
     *
     * @return array{teks_terbaca:bool,catatan:string,kontak:array<string,?string>,cocok:array<string,mixed>|null}
     */
    public static function pindai(string $base64, string $nama, ?string $kriteria, ?string $posisi = null): array
    {
        $bytes = CvBerkas::isi($base64);
        $kosong = ['nama' => null, 'hp' => null, 'email' => null, 'domisili' => null];
        if (CvBerkas::jenisDariKepala(substr($bytes, 0, 12)) !== null && ! str_starts_with($bytes, '%PDF')) {
            return ['teks_terbaca' => false, 'kontak' => $kosong, 'cocok' => null,
                'catatan' => 'Foto CV belum bisa dibaca otomatis. Isi datanya sendiri.'];
        }
        $hasil = EkstraksiCv::dariBerkas($nama, $bytes);
        if ($hasil['teks'] === '') {
            return ['teks_terbaca' => false, 'kontak' => $kosong, 'cocok' => null,
                'catatan' => $hasil['catatan'] !== '' ? $hasil['catatan'] : 'CV tidak berisi teks yang terbaca.'];
        }

        return ['teks_terbaca' => true, 'catatan' => '', 'kontak' => self::kontak($hasil['teks']),
            'cocok' => self::cocok($hasil['teks'], $kriteria, $posisi)];
    }

    /**
     * @return array{nama:?string,hp:?string,email:?string,domisili:?string}
     */
    public static function kontak(string $teks): array
    {
        return ['nama' => self::nama($teks), 'hp' => self::hp($teks),
            'email' => self::email($teks), 'domisili' => self::domisili($teks)];
    }

    /**
     * Criteria of a vacancy found in a CV, split into the parts HR reads:
     * the position title, the skills, and the years of experience asked for.
     * A part the vacancy says nothing about is left out. The overall figure is
     * the average of the parts that remain.
     *
     * @return array{persen:int,ditemukan:array<int,string>,belum:array<int,string>,rincian:array<int,array{bagian:string,persen:int}>}|null null when the vacancy lists no criteria
     */
    public static function cocok(string $teks, ?string $kriteria, ?string $posisi = null): ?array
    {
        $butir = HrisKriteriaTerlarang::buang(self::butir((string) $kriteria));
        if ($butir === []) {
            return null;
        }
        $badan = ' '.self::normal($teks).' ';
        $ada = [];
        $belum = [];
        $keahlian = [];
        $pengalaman = [];
        $punya = self::tahunPengalaman($teks) ?? 0;
        foreach ($butir as $b) {
            $minta = self::tahunDiminta($b);
            if ($minta !== null) {
                $pengalaman[] = min(1, $punya / $minta);
                $kena = $punya >= $minta;
            } else {
                $kena = self::ditemukan($badan, $b);
                $keahlian[] = $kena ? 1 : 0;
            }
            if ($kena) {
                $ada[] = $b;
            } else {
                $belum[] = $b;
            }
        }

        $judul = array_values(array_filter(explode(' ', self::normal((string) $posisi)), fn (string $k) => mb_strlen($k) >= 3));
        $bagian = [
            'POSISI' => array_map(fn (string $k) => str_contains($badan, ' '.$k.' ') ? 1 : 0, $judul),
            'KEAHLIAN' => $keahlian,
            'PENGALAMAN' => $pengalaman,
        ];
        $rincian = [];
        foreach ($bagian as $nama => $nilai) {
            if ($nilai !== []) {
                $rincian[] = ['bagian' => $nama, 'persen' => (int) round(array_sum($nilai) / count($nilai) * 100)];
            }
        }

        return ['persen' => (int) round(array_sum(array_column($rincian, 'persen')) / count($rincian)),
            'ditemukan' => $ada, 'belum' => $belum, 'rincian' => $rincian];
    }

    /**
     * Highest education and years of work the CV text mentions; null when it
     * does not say.
     *
     * @return array{pendidikan:?string,pengalaman_tahun:?int}
     */
    public static function profil(string $teks): array
    {
        $pendidikan = null;
        foreach (['S2' => '/\b(S-?2|magister)\b/iu', 'S1' => '/\b(S-?1|D-?(4|IV)|sarjana)\b/iu', 'D3' => '/\b(D-?(3|III)|diploma)\b/iu',
            'SMA/SMK' => '/\b(?i:SMA|SMK|SMU|STM|SLTA|aliyah)\b|\bMAN\b/u', 'SMP' => '/\b(SMP|MTs|SLTP)\b/iu'] as $jenjang => $pola) {
            if (preg_match($pola, $teks) === 1) {
                $pendidikan = $jenjang;
                break;
            }
        }

        return ['pendidikan' => $pendidikan, 'pengalaman_tahun' => self::tahunPengalaman($teks)];
    }

    /** The lines under the work heading, or the whole text of a CV without headings. */
    public static function bagianKerja(string $teks): string
    {
        $kerja = [];
        $di = $ada = false;
        foreach (preg_split('/\R/u', $teks) ?: [] as $baris) {
            if (count(preg_split('/\s+/u', trim($baris)) ?: []) <= 4) {
                if (preg_match('/pengalaman|riwayat\s+(?:kerja|pekerjaan)|experience|employment/iu', $baris) === 1) {
                    $di = $ada = true;
                } elseif (preg_match('/pendidikan|education|keahlian|skill|sertifikat|pelatihan|data\s+(?:diri|pribadi)|hobi|bahasa/iu', $baris) === 1) {
                    $di = false;
                }
            }
            if ($di) {
                $kerja[] = $baris;
            }
        }

        return $ada && count($kerja) > 1 ? implode("\n", $kerja) : $teks;
    }

    /** Years of experience a criterion asks for; ages ("usia 18 tahun") are not experience. */
    private static function tahunDiminta(string $butir): ?int
    {
        if (preg_match('/\b(usia|umur|berusia|berumur)\b/iu', $butir) === 1
            || preg_match('/(\d{1,2})\s*(?:[-–]\s*\d{1,2}\s*)?\+?\s*(?:tahun|thn|th)\b/iu', $butir, $m) !== 1) {
            return null;
        }

        return (int) $m[1] > 0 ? (int) $m[1] : null;
    }

    /**
     * Years of work from the CV: a stated figure ("pengalaman kasir 3 tahun")
     * wins, else the year ranges under the work heading, overlaps counted once.
     */
    private static function tahunPengalaman(string $teks): ?int
    {
        $disebut = null;
        $rentang = [];
        $diKerja = false;
        $kini = (int) date('Y');
        foreach (preg_split('/\R/u', $teks) ?: [] as $baris) {
            $kerja = preg_match('/pengalaman|riwayat\s+(?:kerja|pekerjaan)|experience|bekerja/iu', $baris) === 1;
            if (count(preg_split('/\s+/u', trim($baris)) ?: []) <= 4) {
                if ($kerja) {
                    $diKerja = true;
                } elseif (preg_match('/pendidikan|education|keahlian|skill|organisasi|sertifikat|pelatihan|data\s+(?:diri|pribadi)/iu', $baris) === 1) {
                    $diKerja = false;
                }
            }
            if ($kerja && preg_match('/(\d{1,2})\s*\+?\s*(?:tahun|thn|years?)\b/iu', $baris, $m) === 1
                && preg_match('/\b(usia|umur|berusia|berumur)\b/iu', $baris) !== 1) {
                $disebut = max((int) $disebut, (int) $m[1]);
            }
            if ($diKerja && preg_match('/\b((?:19|20)\d{2})\b\s*(?:[-–—]|s\.?\/?d\.?|sampai|hingga)\s*(?:[\p{L}]+\s+)?((?:19|20)\d{2}|sekarang|saat ini|kini|present|now)/iu', $baris, $m) === 1) {
                $akhir = ctype_digit($m[2]) ? (int) $m[2] : $kini;
                for ($t = (int) $m[1]; $t < min($akhir, $kini); $t++) {
                    $rentang[$t] = true;
                }
            }
        }

        return $disebut ?? ($rentang === [] ? null : count($rentang));
    }

    /**
     * One criterion per line, comma, semicolon, slash, bullet or " dan ".
     *
     * @return array<int,string>
     */
    public static function butir(string $kriteria): array
    {
        $bagian = preg_split('/[\r\n,;\/•·]+|\s+dan\s+|\s+[-–]\s+|^\s*[-*]\s+/mu', $kriteria) ?: [];
        $hasil = [];
        foreach ($bagian as $b) {
            $b = trim((string) preg_replace('/\s+/u', ' ', $b), " \t.-*");
            if (mb_strlen($b) >= 3 && ! in_array(mb_strtolower($b), $hasil, true)) {
                $hasil[] = mb_strtolower($b);
            }
        }

        return array_slice($hasil, 0, 20);
    }

    private static function ditemukan(string $badan, string $butir): bool
    {
        $n = self::normal($butir);
        if ($n !== '' && str_contains($badan, ' '.$n.' ')) {
            return true;
        }
        $kata = array_values(array_filter(explode(' ', $n),
            fn (string $k) => mb_strlen($k) >= 3 && ! in_array($k, self::KATA_UMUM, true)));
        if ($kata === []) {
            return false;
        }
        $kena = 0;
        foreach ($kata as $k) {
            // Long words also match inside a longer one ("teliti" in "ketelitian").
            if (mb_strlen($k) >= 5 ? str_contains($badan, $k) : str_contains($badan, ' '.$k.' ')) {
                $kena++;
            }
        }

        // One word must be there; with more words, at least half of them.
        return count($kata) === 1 ? $kena === 1 : $kena / count($kata) >= 0.5;
    }

    private static function normal(string $teks): string
    {
        $t = mb_strtolower($teks);
        $t = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);

        return trim($t);
    }

    private static function email(string $teks): ?string
    {
        if (preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $teks, $m) === 1) {
            return mb_substr(strtolower($m[0]), 0, 190);
        }

        return null;
    }

    private static function hp(string $teks): ?string
    {
        if (preg_match_all('/(?:\+62|62|0)\s?8[0-9][\d\h.-]{6,13}\d/', $teks, $m) < 1) {
            return null;
        }
        foreach ($m[0] as $kandidat) {
            try {
                return NomorHp::normal($kandidat);
            } catch (HrisError) {
                continue;
            }
        }

        return null;
    }

    private static function nama(string $teks): ?string
    {
        $baris = array_slice(array_values(array_filter(array_map('trim', preg_split('/\R/u', $teks) ?: []),
            fn (string $b) => $b !== '')), 0, 8);
        foreach ($baris as $b) {
            if (! preg_match('/^[\p{L}][\p{L}.\'’ -]{2,60}$/u', $b)) {
                continue;
            }
            $kata = preg_split('/\s+/u', $b) ?: [];
            if (count($kata) < 2 || count($kata) > 5) {
                continue;
            }
            foreach ($kata as $k) {
                if (in_array(mb_strtolower(trim($k, '.')), self::BUKAN_NAMA, true)) {
                    continue 2;
                }
            }

            return $b === mb_strtoupper($b) ? mb_convert_case($b, MB_CASE_TITLE, 'UTF-8') : $b;
        }

        return null;
    }

    private static function domisili(string $teks): ?string
    {
        if (preg_match('/(?:domisili|alamat|kota)\s*[:\-]\s*([^\r\n]{3,120})/iu', $teks, $m) === 1) {
            return trim($m[1]);
        }

        return null;
    }
}
