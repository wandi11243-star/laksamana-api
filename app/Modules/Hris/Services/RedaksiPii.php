<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Server-side PII redaction (R3): NIK, phone, email and street addresses
 * are masked BEFORE anything leaves for the AI screener (photos never
 * leave at all — only text is sent). HR keeps reading the originals.
 * Pure and unit-tested; returns the redacted text plus what was found
 * (kinds + counts only, never the values).
 */
final class RedaksiPii
{
    /** @return array{teks:string,temuan:array<string,int>} */
    public static function redact(string $teks): array
    {
        $temuan = [];
        $hitung = function (string $kind, string $pattern, string $ganti, string $subjek) use (&$temuan): string {
            $n = 0;
            $out = preg_replace_callback($pattern, function ($m) use (&$n, $ganti) {
                $n++;

                return $ganti;
            }, $subjek);
            if ($n > 0) {
                $temuan[$kind] = $n;
            }

            return $out ?? $subjek;
        };

        // Email first (it contains digits and dots other patterns would eat).
        $teks = $hitung('email', '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[EMAIL]', $teks);
        // Indonesian phones: 08… or +62… with separators, 9–14 digits total.
        $teks = preg_replace_callback(
            '/(?:\+?62|0)[\h.\-]*8[\d\h.\-]{7,13}/u',
            function ($m) use (&$temuan): string {
                $digit = preg_replace('/\D/', '', $m[0]);
                if (strlen($digit) < 9 || strlen($digit) > 14) {
                    return $m[0];
                }
                $temuan['telepon'] = ($temuan['telepon'] ?? 0) + 1;

                return '[TELEPON]';
            }, $teks);
        // NIK: exactly 16 digits standing alone.
        $teks = $hitung('nik', '/(?<!\d)\d{16}(?!\d)/', '[NIK]', (string) $teks);
        // Street addresses: a marker plus the rest of the line ("tetap jalan lancar" is not one).
        $teks = $hitung('alamat',
            '/\b(?:(?i:jl|jln|gg)\b\.?|(?:Jalan|JALAN|Gang|GANG)\h+(?=[\p{Lu}\d])|(?i:rt|rw)[\h.\/]*\d)[^\n]{0,80}/u', '[ALAMAT]', (string) $teks);

        return ['teks' => $teks, 'temuan' => $temuan];
    }

    /** Labels whose line and value go away entirely before a CV is sent to an AI. */
    private const LABEL_IDENTITAS = 'nama(?:\h+(?:lengkap|panggilan|ayah|ibu))?|name|full\h+name|agama|religion|jenis\h+kelamin|gender|sex'
        .'|status\h+(?:perkawinan|pernikahan|nikah|sipil)|marital\h+status|tempat[\h,\/&dan]*tanggal\h+lahir|tempat\h+lahir|tanggal\h+lahir'
        .'|tgl\.?\h+lahir|ttl|(?:date|place)\h+of\h+birth|umur|usia|age|tinggi(?:\h+badan)?|berat(?:\h+badan)?|suku|golongan\h+darah'
        .'|kewarganegaraan|nationality|alamat(?:\h+\p{L}+)?|address|domisili|nik|no\.?\h*ktp';

    /**
     * CV text for an AI: no name, contact, address, birth data, gender,
     * religion or marital status. Work, education and skills stay.
     */
    public static function untukAi(string $teks, string $nama): string
    {
        $baris = preg_split('/\R/u', mb_scrub($teks, 'UTF-8')) ?: [];
        $sisa = [];
        for ($i = 0, $n = count($baris); $i < $n; $i++) {
            $b = trim($baris[$i]);
            if (preg_match('/^[^\p{L}]*(?:'.self::LABEL_IDENTITAS.')\h*(?:[:=\-–](.*))?$/iu', $b, $m) === 1) {
                // In a table the value sits on the next line, sometimes after a lone colon.
                if (trim($m[1] ?? '') === '') {
                    $i += trim($baris[$i + 1] ?? '') === ':' ? 2 : 1;
                }

                continue;
            }
            // "Bandung, 12 Mei 1999" and "Belum menikah" without a label.
            if (preg_match('/^[\p{L}\h.]+,\h*\d{1,2}[\h\/-]+(?:\p{L}+|\d{1,2})[\h\/-]+(?:19|20)\d{2}$/u', $b) === 1
                || preg_match('/^(?:status\h*:?\h*)?(?:belum\h+|sudah\h+)?(?:menikah|kawin|lajang|single|married|cerai)\b.{0,20}$/iu', $b) === 1) {
                continue;
            }
            $sisa[] = $baris[$i];
        }
        $teks = self::redact(implode("\n", $sisa))['teks'];
        $teks = (string) preg_replace(['~\b(?:https?://|www\.)\S+|\b(?:linkedin|instagram|facebook|tiktok)\.com\S*~iu', '/(?<!\S)@[\w.]{3,}/u',
            '/\b(?:usia|umur|berusia|berumur)\h*:?\h*\d{1,2}\h*(?:tahun|thn|th)?\b/iu'], ['[TAUTAN]', '[TAUTAN]', ''], $teks);
        // The whole name first, then its longer words ("Bapak Santoso").
        $kata = array_filter(preg_split('/\s+/u', trim($nama)) ?: [], fn (string $k) => mb_strlen($k) >= 4);
        foreach (array_filter([trim($nama), ...$kata]) as $k) {
            $pola = '/(?<![\p{L}\p{N}])'.preg_replace('/\s+/u', '\s+', preg_quote($k, '/')).'(?![\p{L}\p{N}])/iu';
            $teks = (string) preg_replace($pola, '[NAMA]', $teks);
        }

        return trim($teks);
    }
}
