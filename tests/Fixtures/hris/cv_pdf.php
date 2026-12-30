<?php

declare(strict_types=1);

/** A minimal but valid PDF; objects 1-3 and 5 are the catalog, page tree, page and font, 4 is the page content. */
function cvPdf(string $isi, array $objek = [], string $trailer = ''): string
{
    $objek += [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        4 => cvAliran($isi),
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    ksort($objek);
    $pdf = "%PDF-1.4\n";
    $xref = "0000000000 65535 f \n";
    foreach ($objek as $i => $badan) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= "{$i} 0 obj\n{$badan}\nendobj\n";
    }
    $n = count($objek) + 1;

    return $pdf."xref\n0 {$n}\n{$xref}trailer\n<< /Size {$n} /Root 1 0 R {$trailer} >>\nstartxref\n".strlen($pdf)."\n%%EOF";
}

function cvAliran(string $isi): string
{
    $z = gzcompress($isi, 9);

    return '<< /Filter /FlateDecode /Length '.strlen($z)." >>\nstream\n{$z}\nendstream";
}

/** A minimal DOCX with this word/document.xml. */
function cvDocx(string $xml): string
{
    $tmp = (string) tempnam(sys_get_temp_dir(), 'cv');
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    return $bytes;
}
