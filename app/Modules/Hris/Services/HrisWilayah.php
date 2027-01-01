<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Whether an address as people type it lies in a city. Many write only a
 * district ("Payung Sekaki") or a street, so an address that names no place
 * known here is unclear, never outside.
 */
final class HrisWilayah
{
    public const DI_DALAM = 'DI_DALAM';

    public const DI_LUAR = 'DI_LUAR';

    public const BELUM_JELAS = 'BELUM_JELAS';

    /** Districts and well-known areas, for cities where people leave the city name out. */
    private const KECAMATAN = [
        'pekanbaru' => ['payung sekaki', 'tampan', 'tuah madani', 'tuahmadani', 'bina widya', 'binawidya', 'marpoyan', 'bukit raya', 'tenayan raya',
            'kulim', 'lima puluh', 'limapuluh', 'sail', 'sukajadi', 'senapelan', 'rumbai', 'panam', 'arengka'],
    ];

    /** Other places applicants name: Riau, its neighbours, and the big cities. */
    private const LAIN = ['kampar', 'bangkinang', 'siak', 'perawang', 'pelalawan', 'pangkalan kerinci', 'bengkalis', 'duri', 'dumai', 'rokan hulu',
        'rokan hilir', 'pasir pengaraian', 'bagansiapiapi', 'indragiri hulu', 'indragiri hilir', 'rengat', 'tembilahan', 'kuantan singingi', 'kuansing',
        'teluk kuantan', 'meranti', 'selat panjang', 'padang', 'bukittinggi', 'payakumbuh', 'pariaman', 'solok', 'medan', 'binjai', 'deli serdang',
        'pematangsiantar', 'batam', 'tanjung pinang', 'jambi', 'palembang', 'bengkulu', 'bandar lampung', 'banda aceh', 'jakarta', 'bogor', 'depok',
        'tangerang', 'bekasi', 'bandung', 'semarang', 'yogyakarta', 'surabaya', 'malang', 'denpasar', 'makassar', 'pekanbaru'];

    public static function cek(?string $alamat, string $kota): string
    {
        $kota = self::polos($kota);
        // "Jl. Padang" names a street in any city, not the city of Padang.
        $teks = self::polos((string) preg_replace('/\b(?:jl|jln|jalan|gg|gang|komplek|perum(?:ahan)?)\b\.?[^,;\n]*/iu', ' ', (string) $alamat));
        $semua = self::polos((string) $alamat);
        if ($kota === '' || $semua === '') {
            return self::BELUM_JELAS;
        }
        // "Pekan Baru" is the same city.
        $rapat = fn (string $v): string => str_replace(' ', '', $v);
        if (str_contains($rapat($teks), $rapat($kota))) {
            return self::DI_DALAM;
        }
        foreach (self::LAIN as $lain) {
            if ($lain !== $kota && self::ada($teks, $lain)) {
                return self::DI_LUAR;
            }
        }
        // "Jl. Sudirman Pekanbaru", without a comma.
        if (str_contains($rapat($semua), $rapat($kota))) {
            return self::DI_DALAM;
        }
        foreach (self::KECAMATAN[$kota] ?? [] as $kecamatan) {
            if (self::ada($teks, $kecamatan)) {
                return self::DI_DALAM;
            }
        }

        return self::BELUM_JELAS;
    }

    private static function ada(string $teks, string $kata): bool
    {
        return str_contains(" {$teks} ", " {$kata} ");
    }

    private static function polos(string $v): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($v)));
    }
}
