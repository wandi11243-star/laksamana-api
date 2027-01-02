<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisLowongan;

/**
 * Quick screening (Dec 2026): a score from the application form, before anyone
 * or any AI reads the CV. Rules only, no AI, no database, nothing stored: the
 * age of an application changes every day, so the score is worked out when read.
 *
 * A CV that HR uploaded has no form; its text is read by the same keywords and
 * the reason says so. Every part carries its reason. Missing a requirement only
 * labels an applicant, it never moves one. Age, gender, religion, ethnicity,
 * marital status, health and looks are never read (HrisKriteriaTerlarang).
 */
final class HrisSaringCepat
{
    public const MAKS = 23;

    public const KOTA = 'Pekanbaru';

    /** Lowest education a vacancy may ask for, in order; labels as HrisCvPemindai::profil gives them. */
    public const PENDIDIKAN = ['SMP', 'SMA/SMK', 'D3', 'S1', 'S2'];

    /** An application older than this is flagged. */
    public const HARI_LAMA = 180;

    private const MAKS_KATA = 30;

    private const HARI_MS = 86_400_000;

    private const LAMA = ['LEBIH_3' => [6, 'lebih dari 3 tahun'], 'SATU_TIGA' => [4, '1 sampai 3 tahun'],
        'KURANG_1' => [2, 'kurang dari 1 tahun'], 'BELUM' => [0, 'belum ada pengalaman']];

    /** Kinds of workplace, not positions: those come from the vacancy. */
    private const TEMPAT = ['cafe', 'kafe', 'coffee shop', 'coffeeshop', 'coffee', 'kedai', 'resto', 'restoran', 'restaurant', 'rumah makan', 'hotel', 'bistro', 'f&b', 'food and beverage'];

    /** Other names for the same work, used only while HR has not set keywords. */
    private const SINONIM = [
        ['waiter', 'waitress', 'pramusaji', 'pelayan'],
        ['cook', 'koki', 'juru masak', 'chef', 'kitchen'],
        ['steward', 'dishwasher', 'cuci piring'],
        ['receptionist', 'resepsionis', 'front office', 'front desk', 'penerima tamu'],
        ['barista', 'peracik kopi'],
        ['kasir', 'cashier'],
        ['cleaning service', 'cleaning staff', 'petugas kebersihan'],
    ];

    /**
     * What a vacancy looks for. Until HR sets keywords, the position title is used.
     *
     * @return array{kata_cocok:array<int,string>,kata_berkaitan:array<int,string>,pendidikan_min:?string,kota:string,wajib_domisili:bool,bawaan:bool}
     */
    public static function atur(HrisLowongan $low): array
    {
        $s = is_array($low->saring) ? $low->saring : [];
        $kata = array_values(array_filter((array) ($s['kata_cocok'] ?? []), 'is_string'));

        return ['kata_cocok' => $kata === [] ? self::kataPosisi((string) $low->posisi) : $kata,
            'kata_berkaitan' => array_values(array_filter((array) ($s['kata_berkaitan'] ?? []), 'is_string')),
            'pendidikan_min' => in_array($s['pendidikan_min'] ?? null, self::PENDIDIKAN, true) ? $s['pendidikan_min'] : null,
            'kota' => trim((string) ($s['kota'] ?? '')) ?: self::KOTA,
            'wajib_domisili' => (bool) ($s['wajib_domisili'] ?? false), 'bawaan' => $kata === []];
    }

    /**
     * The setting HR sends, cleaned. Refuses a keyword about a personal trait.
     *
     * @param  array<string,mixed>  $in
     * @return array<string,mixed>
     */
    public static function bersihkan(array $in): array
    {
        $out = [];
        foreach (['kata_cocok', 'kata_berkaitan'] as $k) {
            $out[$k] = [];
            foreach ((array) ($in[$k] ?? []) as $kata) {
                $kata = mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_string($kata) ? $kata : '')), 0, 60);
                if (self::polos($kata) === '' || in_array(mb_strtolower($kata), array_map(mb_strtolower(...), $out[$k]), true)) {
                    continue;
                }
                if (($jenis = HrisKriteriaTerlarang::jenis($kata)) !== null) {
                    throw new HrisError('validation_failed', "Kata kunci \"{$kata}\" menyangkut {$jenis}, jadi tidak boleh dipakai menilai pelamar.", 422);
                }
                $out[$k][] = $kata;
            }
            $out[$k] = array_slice($out[$k], 0, self::MAKS_KATA);
        }

        return $out + ['pendidikan_min' => $in['pendidikan_min'] ?? null,
            'kota' => mb_substr(trim((string) ($in['kota'] ?? '')), 0, 60) ?: self::KOTA, 'wajib_domisili' => (bool) ($in['wajib_domisili'] ?? false)];
    }

    /**
     * Everything about one applicant that does not depend on the vacancy, read once.
     *
     * @param  ?array<string,mixed>  $formulir
     * @return array<string,mixed>
     */
    public static function data(?array $formulir, ?string $teksCv, ?string $domisili, string $sumber, ?int $dibuatMs): array
    {
        $teks = trim((string) $teksCv);
        $lama = (string) ($formulir['pengalaman_lama'] ?? '');
        $cerita = trim((string) ($formulir['pengalaman'] ?? ''));
        $kerja = $teks === '' ? '' : HrisCvPemindai::bagianKerja($teks);
        $profil = $teks === '' ? ['pendidikan' => null, 'pengalaman_tahun' => null] : HrisCvPemindai::profil($teks);
        $alamat = trim((string) (($formulir['domisili'] ?? '') ?: $domisili ?: ($teks === '' ? '' : HrisCvPemindai::kontak($teks)['domisili'])));

        $baca = ['form' => self::polos(self::tanpaSangkalan($cerita)), 'cv' => self::polos(self::tanpaSangkalan($kerja))];

        return $baca + ['tempat' => self::cari($baca, self::TEMPAT),
            'lama' => isset(self::LAMA[$lama]) ? $lama : null, 'tahun_cv' => $profil['pengalaman_tahun'], 'pendidikan' => $profil['pendidikan'],
            'domisili' => $alamat, 'dari_website' => $sumber === 'WEBSITE', 'dibuat' => $dibuatMs,
            // Without a word about past work there is nothing to judge, for or against.
            'cukup' => $cerita !== '' || $teks !== '' || $lama === 'BELUM'];
    }

    /**
     * @param  array<string,mixed>  $d  from data()
     * @param  array<string,mixed>  $a  from atur()
     * @return array{skor:int,maks:int,cukup:bool,relevan:bool,kena_posisi:bool,rincian:array<int,array{bagian:string,nilai:int,maks:int,alasan:string}>,syarat:array<int,array{syarat:string,status:string,alasan:string}>,domisili:string}
     */
    public static function nilai(array $d, array $a, int $nowMs): array
    {
        [$posisi, $kenapaPosisi] = self::posisi($d, $a);
        [$lama, $kenapaLama] = self::lama($d);
        [$baru, $kenapaBaru] = self::kebaruan($d, $nowMs);
        [$tempat, $sumberTempat] = $d['tempat'];
        $wilayah = HrisWilayah::cek($d['domisili'], $a['kota']);
        // The point is for the city the vacancy names; Pekanbaru unless HR changed it.
        $rincian = [
            self::butir('Pengalaman sesuai posisi', $posisi, 9, $kenapaPosisi),
            self::butir('Lama pengalaman', $lama, 6, $kenapaLama),
            self::butir('Kebaruan lamaran', $baru, 4, $kenapaBaru),
            self::butir('Pernah di kafe, resto, atau hotel', $tempat === null ? 0 : 3, 3,
                $tempat === null ? 'Tidak disebut.' : "\"{$tempat}\" ada di {$sumberTempat}."),
            self::butir("Domisili {$a['kota']}", $wilayah === HrisWilayah::DI_DALAM ? 1 : 0, 1, match (true) {
                $d['domisili'] === '' => 'Domisili belum diisi.',
                $wilayah === HrisWilayah::BELUM_JELAS => "\"{$d['domisili']}\" belum jelas kotanya.",
                default => "Domisili: {$d['domisili']}.",
            }),
        ];
        if ($d['cukup'] && $posisi === 0 && $tempat === null) {
            $rincian[] = self::butir('Tidak ada pengalaman relevan', -3, 0, 'Tidak ada kata kunci posisi maupun kafe, resto, atau hotel.');
        }

        return ['skor' => array_sum(array_column($rincian, 'nilai')), 'maks' => self::MAKS, 'cukup' => $d['cukup'], 'relevan' => $posisi > 0 || $tempat !== null, 'kena_posisi' => $posisi > 0,
            'rincian' => $rincian, 'syarat' => self::syarat($d, $a, $wilayah), 'domisili' => $wilayah];
    }

    /** @return array{0:int,1:string} */
    private static function posisi(array $d, array $a): array
    {
        foreach ([[9, $a['kata_cocok'], ''], [5, $a['kata_berkaitan'], ', berkaitan dengan posisi']] as [$nilai, $kata, $ket]) {
            [$kena, $sumber] = self::cari($d, $kata);
            if ($kena !== null) {
                return [$nilai, "\"{$kena}\" ada di {$sumber}{$ket}."];
            }
        }

        return [0, $d['cukup'] ? 'Kata kunci posisi tidak ditemukan.' : 'Belum ada cerita pengalaman atau CV yang terbaca.'];
    }

    /** @return array{0:int,1:string} */
    private static function lama(array $d): array
    {
        if ($d['lama'] !== null) {
            [$nilai, $label] = self::LAMA[$d['lama']];

            return [$nilai, "Jawaban formulir: {$label}."];
        }
        $t = $d['tahun_cv'];

        return $t === null ? [0, 'Lama pengalaman tidak disebut.'] : [$t > 3 ? 6 : ($t >= 1 ? 4 : 2), "Terbaca di CV: {$t} tahun."];
    }

    /** @return array{0:int,1:string} */
    private static function kebaruan(array $d, int $nowMs): array
    {
        // For a CV HR uploaded, the date on record is the upload, not the application.
        if (! $d['dari_website'] || $d['dibuat'] === null) {
            return [0, 'Tanggal melamar tidak diketahui (CV dimasukkan HR).'];
        }
        $hari = self::hari($d['dibuat'], $nowMs);

        return [match (true) {
            $hari <= 30 => 4,
            $hari <= 90 => 3,
            $hari <= self::HARI_LAMA => 1,
            default => 0,
        }, $hari === 0 ? 'Melamar hari ini.' : "Melamar {$hari} hari lalu."];
    }

    public static function hari(int $dibuatMs, int $nowMs): int
    {
        return max(0, intdiv($nowMs - $dibuatMs, self::HARI_MS));
    }

    /** @return array<int,array{syarat:string,status:string,alasan:string}> status TERPENUHI, TIDAK or BELUM_JELAS */
    private static function syarat(array $d, array $a, string $wilayah): array
    {
        $out = [];
        if ($a['pendidikan_min'] !== null) {
            $punya = $d['pendidikan'];
            $out[] = ['syarat' => "Pendidikan minimal {$a['pendidikan_min']}", 'status' => match (true) {
                $punya === null => 'BELUM_JELAS',
                array_search($punya, self::PENDIDIKAN, true) >= array_search($a['pendidikan_min'], self::PENDIDIKAN, true) => 'TERPENUHI',
                default => 'TIDAK',
            }, 'alasan' => $punya === null ? 'Pendidikan belum terbaca di CV.' : "Pendidikan tertinggi yang terbaca di CV: {$punya}."];
        }
        if ($a['wajib_domisili']) {
            $out[] = ['syarat' => "Berdomisili di {$a['kota']}", 'status' => [HrisWilayah::DI_DALAM => 'TERPENUHI', HrisWilayah::DI_LUAR => 'TIDAK',
                HrisWilayah::BELUM_JELAS => 'BELUM_JELAS'][$wilayah], 'alasan' => $d['domisili'] === '' ? 'Domisili belum diisi.' : "Domisili tertulis: {$d['domisili']}."];
        }

        return $out;
    }

    /**
     * The first keyword found, the form before the CV.
     *
     * @param  array<int,string>  $kata
     * @return array{0:?string,1:string}
     */
    private static function cari(array $d, array $kata): array
    {
        foreach (['form' => 'jawaban formulir', 'cv' => 'CV'] as $dari => $label) {
            foreach ($d[$dari] === '' ? [] : $kata as $k) {
                // "waiter" also finds "waiters" and the other way round.
                $p = self::polos($k);
                $p = mb_strlen($p) > 4 ? (string) preg_replace('/s$/u', '', $p) : $p;
                if ($p !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($p, '/').'s?(?![\p{L}\p{N}])/u', $d[$dari]) === 1) {
                    return [$k, $label];
                }
            }
        }

        return [null, ''];
    }

    /** "Belum pernah jadi barista" and "ingin belajar kopi" are not experience. */
    private static function tanpaSangkalan(string $teks): string
    {
        $kalimat = preg_split('/[\r\n.;,]+|\s+(?:tapi|tetapi|namun)\s+/iu', $teks) ?: [];

        return implode("\n", array_filter($kalimat, fn (string $k) => preg_match('/\b(belum|tidak|tak|bukan|tanpa|ingin|mau|berminat|tertarik|melamar)\b/iu', $k) !== 1));
    }

    /** @return array<int,string> "Kitchen Crew (Cook, Steward)" gives kitchen crew, cook and steward, and their other names */
    private static function kataPosisi(string $posisi): array
    {
        $kata = array_filter(array_map(fn (string $k) => trim(mb_strtolower($k)),
            preg_split('/[(),\/&+]|\s+(?:dan|atau|and|or)\s+/iu', $posisi) ?: []), fn (string $k) => mb_strlen($k) >= 3);
        foreach (self::SINONIM as $sama) {
            if (self::cari(['form' => self::polos($posisi), 'cv' => ''], $sama)[0] !== null) {
                array_push($kata, ...$sama);
            }
        }

        return array_values(array_unique($kata));
    }

    /** @return array{bagian:string,nilai:int,maks:int,alasan:string} */
    private static function butir(string $bagian, int $nilai, int $maks, string $alasan): array
    {
        return ['bagian' => $bagian, 'nilai' => $nilai, 'maks' => $maks, 'alasan' => $alasan];
    }

    private static function polos(string $v): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($v)));
    }
}
