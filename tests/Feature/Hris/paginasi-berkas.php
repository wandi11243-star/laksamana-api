<?php

/** [id, nama, jabatan, organisasi, pokok, makan, bonus, denda, kasbon, thp?] */
function paginasiBerkasDari(array $orang, ?int $grandTotal = null, string $judul = 'Salary Report 1 2026'): string
{
    $rows = [1 => ['PT Contoh'], 2 => [$judul],
        3 => ['Employee ID', 'Full Name', 'Job Position', 'Organization', 'Basic Salary', 'Allowance', '', 'Total Allowance',
            'Deduction', '', 'Total Deduction', 'PPH 21 Payment', 'Take Home Pay'],
        4 => ['', '', '', '', '', 'Tunjangan Makan', 'Bonus', '', 'Denda Keterlambatan', 'Kasbon', '', '', '']];
    $jml = array_fill(4, 9, 0);
    foreach ($orang as $o) {
        [$id, $nama, $jab, $org, $pokok, $makan, $bonus, $denda, $kasbon] = $o;
        $r = [$id, $nama, $jab, $org, $pokok, $makan, $bonus, $makan + $bonus, $denda, $kasbon, $denda + $kasbon, 0,
            $o[9] ?? $pokok + $makan + $bonus - $denda - $kasbon];
        foreach ($jml as $i => $v) {
            $jml[$i] = $v + $r[$i];
        }
        $rows[] = $r;
    }
    if ($grandTotal !== null) {
        $jml[12] = $grandTotal;
    }
    $rows[] = ['GRAND TOTAL', '', '', ''] + $jml;
    $xml = '';
    foreach ($rows as $n => $r) {
        $xml .= '<row r="'.$n.'">';
        foreach ($r as $i => $v) {
            $ref = chr(65 + $i).$n;
            $xml .= is_int($v) ? "<c r=\"{$ref}\"><v>{$v}</v></c>" : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>{$v}</t></is></c>";
        }
        $xml .= '</row>';
    }
    $path = tempnam(sys_get_temp_dir(), 'gaji-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/worksheets/sheet1.xml',
        '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData></worksheet>');
    $zip->close();

    return $path;
}

function paginasiBerkas(): string
{
    return paginasiBerkasDari([['101', 'Rina Uji', 'Waiter', 'FOH', 1000000, 500000, 0, 20000, 0],
        ['102', 'Budi Uji', 'Finance', 'Office', 3000000, 600000, 100000, 0, 500000]], null, 'Salary Report 12 2025');
}
