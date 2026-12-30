<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * CV text extraction in pure PHP: no shell, no binaries (shared cPanel has
 * neither). PDFs go through PembacaPdf, which decodes the embedded fonts that
 * Word and browsers write; scanned/image-only PDFs yield nothing (OCR is out of
 * scope). Word files go through PembacaDocx. Anything else is refused with the
 * reason, never with half text presented as full.
 */
final class EkstraksiCv
{
    public const MAKS_HURUF = 200000;

    public const MAKS_BAIT = 10 * 1024 * 1024;

    /** @return array{teks:string,catatan:string} */
    public static function dariBerkas(string $nama, string $bytes): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAKS_BAIT) {
            throw new HrisError('validation_failed', 'Berkas CV kosong atau melebihi 10 MB.', 422);
        }
        $ext = strtolower((string) pathinfo($nama, PATHINFO_EXTENSION));

        return match ($ext) {
            'pdf' => self::dariPdf($bytes),
            'docx' => self::dariDocx($bytes),
            'txt' => ['teks' => self::potong(mb_scrub($bytes, 'UTF-8')), 'catatan' => ''],
            default => throw new HrisError('validation_failed', 'CV harus PDF, DOCX, atau TXT.', 422),
        };
    }

    /**
     * A PDF that cannot be read (scan, password, damaged, too heavy) comes back
     * empty with the reason; it never throws once the file starts like a PDF.
     *
     * @return array{teks:string,catatan:string}
     */
    public static function dariPdf(string $bytes): array
    {
        if (! str_starts_with($bytes, '%PDF-')) {
            throw new HrisError('validation_failed', 'Berkas bukan PDF yang valid.', 422);
        }
        try {
            $teks = self::rapikan(PembacaPdf::baca($bytes, self::MAKS_HURUF));
        } catch (\Throwable) {
            $teks = '';
        }
        if ($teks !== '') {
            return ['teks' => $teks, 'catatan' => ''];
        }

        return ['teks' => '', 'catatan' => str_contains($bytes, '/Encrypt')
            ? 'PDF terkunci, jadi isinya tidak bisa dibaca.'
            : 'PDF tanpa teks terbaca (kemungkinan hasil pindaian).'];
    }

    /** @return array{teks:string,catatan:string} */
    public static function dariDocx(string $bytes): array
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new HrisError('validation_failed', 'DOCX tidak didukung di server ini.', 422);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cv');
        file_put_contents($tmp, $bytes);
        try {
            $teks = self::rapikan(PembacaDocx::baca($tmp));
        } catch (HrisError $e) {
            throw $e;
        } catch (\Throwable) {
            $teks = '';
        } finally {
            @unlink($tmp);
        }

        return ['teks' => $teks, 'catatan' => $teks === '' ? 'DOCX tanpa teks terbaca.' : ''];
    }

    /**
     * Valid UTF-8 without control characters, or '' when fewer than half of the
     * characters are letters or digits (a font without a character map).
     */
    private static function rapikan(string $teks): string
    {
        $teks = (string) preg_replace('/[^\P{C}\n\t]+/u', '', str_replace(["\r\n", "\r"], "\n", mb_scrub($teks, 'UTF-8')));
        $teks = self::potong((string) preg_replace(['/[ \t\x{00A0}]+/u', '/ ?\n ?/'], [' ', "\n"], $teks));
        $isi = (string) preg_replace('/\s+/u', '', $teks);
        $huruf = (int) preg_match_all('/[\p{L}\p{N}]/u', $isi);

        return $isi !== '' && $huruf / mb_strlen($isi) >= 0.5 ? $teks : '';
    }

    private static function potong(string $teks): string
    {
        $teks = trim(preg_replace('/\n{3,}/', "\n\n", $teks));
        if (mb_strlen($teks) > self::MAKS_HURUF) {
            $teks = mb_substr($teks, 0, self::MAKS_HURUF);
        }

        return $teks;
    }
}
