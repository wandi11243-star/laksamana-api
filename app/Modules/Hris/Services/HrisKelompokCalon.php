<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Which tab of "Daftar Calon Karyawan" an applicant is under. A label worked
 * out when the list is read: nobody is moved or archived by it, HR does that.
 *
 * The recruitment agent's reading of the CV wins over the quick score. Someone
 * without a vacancy who has relevant experience is worth keeping, whatever the
 * score says: no vacancy they were compared with is the one they applied for.
 */
final class HrisKelompokCalon
{
    public const COCOK = 'COCOK';

    public const POTENSIAL = 'POTENSIAL';

    public const BELUM_COCOK = 'BELUM_COCOK';

    public const BELUM_PASTI = 'BELUM_PASTI';

    public const SEMUA = [self::COCOK, self::POTENSIAL, self::BELUM_PASTI, self::BELUM_COCOK];

    /** Share of the quick score, in percent. The page colours the score at the same marks. */
    private const TINGGI = 70;

    private const RENDAH = 40;

    /**
     * @param  bool  $punyaLowongan  applied for a vacancy that is still being filled
     * @param  ?array<string,mixed>  $s  from HrisSaringCepat::nilai()
     * @param  array<int,array{posisi:string,kelompok:string,skor:int}>  $bot  readings for the vacancies compared with
     * @return array{0:string,1:string} the group and why
     */
    public static function tentukan(bool $punyaLowongan, ?array $s, array $bot): array
    {
        usort($bot, fn (array $a, array $b) => $b['skor'] <=> $a['skor']);
        $kelompokBot = array_column($bot, 'kelompok');
        $i = array_search('POTENSIAL', $kelompokBot, true);
        if ($i !== false) {
            return $punyaLowongan
                ? [self::COCOK, "Bot menilai cocok untuk {$bot[$i]['posisi']} (skor {$bot[$i]['skor']})."]
                : [self::POTENSIAL, "Bot menilai cocok untuk {$bot[$i]['posisi']} (skor {$bot[$i]['skor']}), tapi belum punya lowongan."];
        }

        return $punyaLowongan ? self::berlowongan($s, $bot, $kelompokBot) : self::tanpaLowongan($s, $bot);
    }

    /** @return array{0:string,1:string} */
    private static function berlowongan(?array $s, array $bot, array $kelompokBot): array
    {
        if ($bot !== []) {
            return array_diff($kelompokBot, [HrisCvAnalisa::TIDAK_SYARAT, 'KURANG_COCOK']) === []
                ? [self::BELUM_COCOK, "Bot menilai belum cocok untuk {$bot[0]['posisi']} (skor {$bot[0]['skor']})."]
                : [self::BELUM_PASTI, "Bot menilai perlu dicek lagi untuk {$bot[0]['posisi']} (skor {$bot[0]['skor']})."];
        }
        if ($s === null || ! $s['cukup']) {
            return [self::BELUM_PASTI, 'Belum ada cerita pengalaman atau CV yang terbaca.'];
        }
        foreach ($s['syarat'] as $x) {
            if ($x['status'] === 'TIDAK') {
                return [self::BELUM_COCOK, "Syarat belum terpenuhi: {$x['syarat']}."];
            }
        }
        $persen = max(0, (int) round($s['skor'] / $s['maks'] * 100));

        return match (true) {
            $persen >= self::TINGGI => [self::COCOK, "Nilai saring cepat {$persen}%."],
            $persen < self::RENDAH => [self::BELUM_COCOK, "Nilai saring cepat hanya {$persen}%."],
            default => [self::BELUM_PASTI, "Nilai saring cepat sedang, {$persen}%."],
        };
    }

    /** @return array{0:string,1:string} */
    private static function tanpaLowongan(?array $s, array $bot): array
    {
        return match (true) {
            $s === null || (! $s['cukup'] && $bot === []) => [self::BELUM_PASTI, 'Belum ada cerita pengalaman atau CV yang terbaca.'],
            $s['relevan'] => [self::POTENSIAL, 'Punya pengalaman yang relevan, tapi belum punya lowongan.'],
            default => [self::BELUM_COCOK, 'Belum punya lowongan dan pengalaman relevan tidak ditemukan.'],
        };
    }
}
