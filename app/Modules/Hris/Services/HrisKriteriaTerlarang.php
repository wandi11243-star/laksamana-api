<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Personal traits that must never decide who gets hired. A criterion that names
 * one is left out of every score, by keyword and by AI, and HR is told so.
 */
final class HrisKriteriaTerlarang
{
    // Each pattern steps around the ordinary use of the same word ("suku cadang", "single origin").
    private const POLA = [
        'umur' => '/\b(umur|usia|berumur|berusia|tahun\s+kelahiran)\b/iu',
        'gender' => '/\b(pria|wanita|perempuan|laki[\s-]*laki|cowok|cewek|gender|jenis\s+kelamin)\b/iu',
        'agama' => '/\b(agama|beragama|muslim|muslimah|islam|kristen|katolik|hindu|buddha|konghucu|(?:ber)?(?:hijab|jilbab|kerudung))\b/iu',
        'suku' => '/\b(etnis|keturunan|pribumi|suku(?!\s+(?:cadang|bunga)))\b/iu',
        'status nikah' => '/\b((?:belum|sudah|tidak|status)\s+(?:menikah|nikah|kawin|berkeluarga)|(?:status|masih)\s+single|lajang|janda|duda|perkawinan|pernikahan)\b/iu',
        'kesehatan' => '/\b(sehat\s+(?:jasmani|rohani|fisik)|(?:kondisi|riwayat|surat)\s+(?:kesehatan|penyakit|sehat)|hamil|disabilitas|difabel|cacat|buta\s+warna)\b/iu',
        'penampilan' => '/\b(berpenampilan|penampilan(?!\s+(?:makanan|minuman|hidangan|produk|piring|menu))|good\s*looking|cantik|ganteng|tampan|(?:tinggi|berat)\s+badan|tato|bertato|bertindik)\b/iu',
    ];

    /** The trait a text names, or null when it names none. */
    public static function jenis(string $teks): ?string
    {
        foreach (self::POLA as $jenis => $pola) {
            if (preg_match($pola, $teks) === 1) {
                return $jenis;
            }
        }

        return null;
    }

    /**
     * @param  array<int,string>  $butir
     * @return array<int,string>
     */
    public static function buang(array $butir): array
    {
        return array_values(array_filter($butir, fn (string $b) => self::jenis($b) === null));
    }

    /**
     * @param  array<int,string>  $butir
     * @return array<int,array{teks:string,jenis:string}>
     */
    public static function temuan(array $butir): array
    {
        $out = [];
        foreach ($butir as $b) {
            if (($jenis = self::jenis($b)) !== null) {
                $out[] = ['teks' => $b, 'jenis' => $jenis];
            }
        }

        return $out;
    }
}
