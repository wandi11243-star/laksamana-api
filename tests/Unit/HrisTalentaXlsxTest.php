<?php

use App\Modules\Hris\Services\HrisTalentaXlsx;

function talentaWorkbook(array $scheduleCells, array $shiftCells = [], string $employeeId = '00118', string $employeeName = 'Nama Contoh'): string
{
    $path = tempnam(sys_get_temp_dir(), 'talenta-').'.xlsx';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $schedule = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    $schedule .= '<row r="1"><c r="A1" t="inlineStr"><is><t>Schedule Tue 01/12/26 to Thu 31/12/26</t></is></c></row>';
    $schedule .= '<row r="3">';
    foreach (['A3' => 'ID', 'B3' => 'Employee', 'C3' => 'Scheduled hour'] as $ref => $value) {
        $schedule .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.$value.'</t></is></c>';
    }
    $weekdays = ['Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun', 'Mon'];
    for ($i = 0; $i < 31; $i++) {
        $date = new DateTimeImmutable('2026-12-01 +'.$i.' days');
        $schedule .= '<c r="'.talentaCol($i + 4).'3" t="inlineStr"><is><t>'.$weekdays[(int) $date->format('N') - 2 < 0 ? 6 : (int) $date->format('N') - 2].' '.$date->format('d/m/y').'</t></is></c>';
    }
    $schedule .= '</row><row r="4"><c r="A4" t="inlineStr"><is><t>'.$employeeId.'</t></is></c><c r="B4" t="inlineStr"><is><t>'.$employeeName.'</t></is></c><c r="C4"><v>300</v></c>';
    foreach ($scheduleCells as $i => $value) {
        $schedule .= '<c r="'.talentaCol($i + 4).'4" t="inlineStr"><is><t>'.$value.'</t></is></c>';
    }
    $schedule .= '</row></sheetData></worksheet>';
    $shift = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="3">';
    foreach (['A3' => 'Name', 'B3' => 'Work Start', 'C3' => 'Work End', 'D3' => 'Break start', 'E3' => 'Break end'] as $ref => $value) {
        $shift .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.$value.'</t></is></c>';
    }
    $shift .= '</row>';
    foreach ($shiftCells as $i => [$name, $start, $end]) {
        $shift .= '<row r="'.($i + 4).'"><c r="A'.($i + 4).'" t="inlineStr"><is><t>'.$name.'</t></is></c><c r="B'.($i + 4).'" t="inlineStr"><is><t>'.$start.'</t></is></c><c r="C'.($i + 4).'" t="inlineStr"><is><t>'.$end.'</t></is></c></row>';
    }
    $zip->addFromString('xl/worksheets/sheet1.xml', $schedule);
    $zip->addFromString('xl/worksheets/sheet2.xml', $shift.'</sheetData></worksheet>');
    $zip->close();

    return $path;
}

function talentaCol(int $n): string
{
    $out = '';
    while ($n > 0) {
        $n--;
        $out = chr(65 + $n % 26).$out;
        $n = intdiv($n, 26);
    }

    return $out;
}

it('parses a validated Talenta workbook without converting employee ids to numbers', function () {
    $path = talentaWorkbook(['M'."\n".'11:00 - 21:00', ''], [['M | MIDDLE', '11:00', '21:00']]);
    try {
        $parsed = app(HrisTalentaXlsx::class)->parse($path);
        expect($parsed['tanggal_dari'])->toBe('2026-12-01')
            ->and($parsed['people'][0]['talenta_id'])->toBe('00118')
            ->and($parsed['people'][0]['cells'][0]['shift_sumber'])->toBe('M')
            ->and($parsed['people'][0]['cells'][1]['kosong'])->toBeTrue();
    } finally {
        unlink($path);
    }
});

it('restores leading zeroes from an explicit numeric Excel zero mask', function () {
    $path = talentaWorkbook([], [['M | MIDDLE', '11:00', '21:00']], '00118');
    try {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = str_replace('<c r="A4" t="inlineStr"><is><t>00118</t></is></c>', '<c r="A4" s="1"><v>118</v></c>', $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="00000"/></numFmts><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="164" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $zip->close();
        expect(app(HrisTalentaXlsx::class)->parse($path)['people'][0]['talenta_id'])->toBe('00118');
    } finally {
        unlink($path);
    }
});

it('rejects a weekday that does not match the date', function () {
    $path = talentaWorkbook([], [['M | MIDDLE', '11:00', '21:00']]);
    try {
        // Alter one date in the zipped sheet to make the weekday inconsistent.
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $xml = str_replace('Tue 01/12/26', 'Mon 01/12/26', $xml);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();
        expect(fn () => app(HrisTalentaXlsx::class)->parse($path))->toThrow(RuntimeException::class);
    } finally {
        unlink($path);
    }
});

it('keeps a valid but unknown source shift available for explicit mapping', function () {
    $path = talentaWorkbook(['X'."\n".'11:00 - 21:00'], [['M | MIDDLE', '11:00', '21:00']]);
    try {
        $parsed = app(HrisTalentaXlsx::class)->parse($path);
        expect($parsed['people'][0]['cells'][0]['shift_sumber'])->toBe('X')
            ->and($parsed['people'][0]['cells'][0]['shift_sumber_valid'])->toBeTrue();
    } finally {
        unlink($path);
    }
});

it('rejects a populated schedule row without a Talenta id', function () {
    $path = talentaWorkbook(['M'."\n".'11:00 - 21:00'], [['M | MIDDLE', '11:00', '21:00']]);
    try {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $xml = preg_replace('/<c r="A4"[^>]*>.*?<\/c>/', '', $xml);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();
        expect(fn () => app(HrisTalentaXlsx::class)->parse($path))->toThrow(RuntimeException::class);
    } finally {
        unlink($path);
    }
});
