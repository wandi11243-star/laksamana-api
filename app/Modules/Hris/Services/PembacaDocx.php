<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Text of a Word file, one line per paragraph. Page headers come first and
 * footers last, because CV templates often keep the name and the phone number
 * there. Every table cell and text box starts on its own line.
 */
final class PembacaDocx
{
    /** Unpacked XML of all parts together; a CV stays far below this, a zip bomb does not. */
    private const MAKS_XML = 8 * 1024 * 1024;

    private const MAKS_BAGIAN = 12;

    /**
     * @throws HrisError when the file is not a DOCX
     * @throws \RuntimeException when it is over the budget or its XML is damaged
     */
    public static function baca(string $path): string
    {
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new HrisError('validation_failed', 'Berkas bukan DOCX yang valid.', 422);
        }
        try {
            $sisa = self::MAKS_XML;
            $teks = [];
            foreach (self::bagian($zip) as $nama) {
                $xml = (string) $zip->getFromName($nama, $sisa + 1);
                $sisa -= strlen($xml);
                if ($sisa < 0) {
                    throw new \RuntimeException('DOCX terlalu berat untuk dibaca.');
                }
                $teks[] = self::teks($xml);
            }
        } finally {
            $zip->close();
        }

        // First-page, odd and even headers usually repeat each other.
        return implode("\n", array_unique($teks));
    }

    /** @return array<int,string> headers, the document, then footers */
    private static function bagian(\ZipArchive $zip): array
    {
        $urut = ['header' => [], 'document' => [], 'footer' => []];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nama = (string) $zip->getNameIndex($i);
            if (preg_match('~^word/(header|document|footer)\d*\.xml$~', $nama, $m) === 1) {
                $urut[$m[1]][] = $nama;
            }
        }
        if ($urut['document'] === []) {
            return [];
        }
        sort($urut['header'], SORT_NATURAL);
        sort($urut['footer'], SORT_NATURAL);

        return array_merge(array_slice($urut['header'], 0, self::MAKS_BAGIAN),
            array_slice($urut['document'], 0, 1), array_slice($urut['footer'], 0, self::MAKS_BAGIAN));
    }

    private static function teks(string $xml): string
    {
        // Word never writes a DTD; refusing it closes the door on entity tricks.
        if ($xml === '' || str_contains($xml, '<!DOCTYPE')) {
            throw new \RuntimeException('XML DOCX tidak bisa dibaca.');
        }
        $lama = libxml_use_internal_errors(true);
        try {
            $r = \XMLReader::XML($xml, null, LIBXML_NONET);
            if (! $r instanceof \XMLReader) {
                throw new \RuntimeException('XML DOCX tidak bisa dibaca.');
            }
            $teks = '';
            $lanjut = $r->read();
            while ($lanjut) {
                // Properties hold tab stops, not text; Fallback repeats a text box for old Word versions.
                if ($r->nodeType === \XMLReader::ELEMENT && in_array($r->name, ['w:pPr', 'w:rPr', 'mc:Fallback'], true)) {
                    $lanjut = $r->next();

                    continue;
                }
                if ($r->nodeType === \XMLReader::ELEMENT) {
                    $teks .= match ($r->name) {
                        'w:t' => $r->readString(),
                        'w:tab', 'w:ptab' => "\t",
                        'w:br', 'w:cr', 'w:txbxContent' => "\n",
                        'w:noBreakHyphen' => '-',
                        default => '',
                    };
                } elseif ($r->nodeType === \XMLReader::END_ELEMENT && $r->name === 'w:p') {
                    $teks .= "\n";
                }
                $lanjut = $r->read();
            }
            foreach (libxml_get_errors() as $e) {
                if ($e->level === LIBXML_ERR_FATAL) {
                    throw new \RuntimeException('XML DOCX rusak.');
                }
            }

            return $teks;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($lama);
        }
    }
}
