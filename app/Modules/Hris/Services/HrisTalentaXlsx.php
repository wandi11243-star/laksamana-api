<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/** Reads only the two expected worksheets; formulas are never evaluated. */
final class HrisTalentaXlsx
{
    private const MAX_FILE = 12 * 1024 * 1024;

    private const MAX_EXPANDED = 48 * 1024 * 1024;

    private const MAX_ENTRIES = 64;

    private const MAX_ROWS = 6000;

    public function parse(string $path): array
    {
        return $this->buka($path, function (ZipArchive $zip): array {
            $shared = $this->shared($zip);
            $styles = $this->styles($zip);

            return $this->normalize($this->sheet($zip, 'xl/worksheets/sheet1.xml', $shared, $styles),
                $this->sheet($zip, 'xl/worksheets/sheet2.xml', $shared, $styles));
        });
    }

    /** First worksheet as [row => [column => text]], under the same file limits. */
    public function lembarPertama(string $path): array
    {
        return $this->buka($path, fn (ZipArchive $zip): array => $this->sheet($zip, 'xl/worksheets/sheet1.xml',
            $this->shared($zip), $this->styles($zip), false));
    }

    private function buka(string $path, callable $baca): array
    {
        if (! is_file($path) || filesize($path) > self::MAX_FILE || ! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Berkas XLSX tidak valid atau terlalu besar.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Berkas XLSX tidak dapat dibuka.');
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new RuntimeException('Struktur XLSX memiliki terlalu banyak bagian.');
            }
            $expanded = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if (str_starts_with($name, '/') || str_contains($name, '../') || str_contains($name, '\\')) {
                    throw new RuntimeException('Struktur XLSX tidak aman.');
                }
                $expanded += (int) ($stat['size'] ?? 0);
            }
            if ($expanded > self::MAX_EXPANDED) {
                throw new RuntimeException('Isi XLSX terlalu besar setelah diekstrak.');
            }

            return $baca($zip);
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $name): SimpleXMLElement
    {
        $raw = $zip->getFromName($name);
        if ($raw === false || strlen($raw) > self::MAX_EXPANDED || str_contains(strtoupper($raw), '<!DOCTYPE')) {
            throw new RuntimeException('Bagian XLSX tidak valid.');
        }
        $xml = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        if (! $xml) {
            throw new RuntimeException('XML XLSX tidak valid.');
        }

        return $xml;
    }

    private function shared(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $out = [];
        foreach ($this->xml($zip, 'xl/sharedStrings.xml')->si as $item) {
            $out[] = isset($item->t) ? (string) $item->t : implode('', array_map('strval', iterator_to_array($item->r)));
        }

        return $out;
    }

    private function styles(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return [];
        }
        $xml = $this->xml($zip, 'xl/styles.xml');
        $formats = [];
        foreach ($xml->numFmts->numFmt ?? [] as $format) {
            $formats[(int) $format['numFmtId']] = (string) $format['formatCode'];
        }
        $masks = [];
        $index = 0;
        foreach ($xml->cellXfs->xf ?? [] as $style) {
            $formatId = (int) $style['numFmtId'];
            $format = $formats[$formatId] ?? null;
            if (is_string($format) && preg_match('/^0+$/', $format)) {
                $masks[$index] = strlen($format);
            }
            $index++;
        }

        return $masks;
    }

    private function sheet(ZipArchive $zip, string $path, array $shared, array $styles, bool $idBernol = true): array
    {
        $rows = [];
        foreach ($this->xml($zip, $path)->sheetData->row as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                throw new RuntimeException('XLSX memiliki terlalu banyak baris.');
            }
            $rowNumber = (int) $row['r'];
            $cells = [];
            foreach ($row->c as $cell) {
                $ref = (string) $cell['r'];
                if (! preg_match('/^([A-Z]+)([0-9]+)$/', $ref, $m)) {
                    continue;
                }
                $col = 0;
                foreach (str_split($m[1]) as $letter) {
                    $col = $col * 26 + ord($letter) - 64;
                }
                if (array_key_exists($col, $cells)) {
                    throw new RuntimeException('Sel XML XLSX duplikat.');
                }
                $value = (string) ($cell->v ?? '');
                if ((string) $cell['t'] === 's') {
                    $value = (string) ($shared[(int) $value] ?? '');
                } elseif ((string) $cell['t'] === 'inlineStr') {
                    $value = (string) ($cell->is->t ?? '');
                }
                // Preserve only plain text/numeric values. Formula cells are rejected.
                if (isset($cell->f)) {
                    throw new RuntimeException('Rumus XLSX tidak didukung.');
                }
                if ($idBernol && $col === 1 && $rowNumber > 3 && $value !== '' && ! in_array((string) $cell['t'], ['s', 'inlineStr', 'str'], true)) {
                    $width = $styles[(int) ($cell['s'] ?? 0)] ?? null;
                    if ($width === null || ! preg_match('/^\d+$/', $value)) {
                        throw new RuntimeException('ID Talenta numerik harus memakai format nol tetap agar nol di depan tetap utuh.');
                    }
                    $value = str_pad($value, $width, '0', STR_PAD_LEFT);
                }
                $cells[$col] = trim($value);
            }
            if (array_key_exists($rowNumber, $rows)) {
                throw new RuntimeException('Baris XML XLSX duplikat.');
            }
            $rows[$rowNumber] = $cells;
        }

        return $rows;
    }

    private function normalize(array $schedule, array $shiftSheet): array
    {
        $headers = $schedule[3] ?? [];
        if (array_slice($headers, 1, 3, true) !== [2 => 'Employee ID', 3 => 'Employee', 4 => 'Scheduled hour']) {
            // Workbook header labels can be localized; positions and unique date headers are the contract.
            if (($headers[1] ?? '') !== 'ID' || ($headers[2] ?? '') !== 'Employee' || ($headers[3] ?? '') !== 'Scheduled hour') {
                throw new RuntimeException('Header Schedule baris 3 tidak sesuai.');
            }
        }
        $dates = [];
        for ($c = 4; $c <= 34 && ! empty($headers[$c]); $c++) {
            $label = (string) ($headers[$c] ?? '');
            if (! preg_match('/^([A-Za-z]{3})\s+(\d{2})\/(\d{2})\/(\d{2})$/', $label, $m)) {
                throw new RuntimeException('Header tanggal Schedule tidak lengkap atau tidak valid.');
            }
            $year = 2000 + (int) $m[4];
            if (! checkdate((int) $m[3], (int) $m[2], $year)) {
                throw new RuntimeException('Tanggal Schedule tidak valid.');
            }
            $date = sprintf('%04d-%02d-%02d', $year, (int) $m[3], (int) $m[2]);
            if (strtolower(date('D', strtotime($date))) !== strtolower($m[1])) {
                throw new RuntimeException('Nama hari pada header tidak cocok dengan tanggal.');
            }
            if (isset($dates[$date])) {
                throw new RuntimeException('Tanggal Schedule duplikat.');
            }
            $dates[$c] = $date;
        }
        for ($afterDates = $c; $afterDates <= 34; $afterDates++) {
            if (! empty($headers[$afterDates])) {
                throw new RuntimeException('Header tanggal Schedule memiliki celah.');
            }
        }
        if (count($dates) < 28 || count($dates) > 31) {
            throw new RuntimeException('Jumlah kolom tanggal Schedule tidak sesuai bulan.');
        }
        $dateValues = array_values($dates);
        foreach ($dateValues as $i => $date) {
            if ($i > 0 && $date !== date('Y-m-d', strtotime($dateValues[$i - 1].' +1 day'))) {
                throw new RuntimeException('Tanggal Schedule harus berurutan tanpa celah.');
            }
        }
        $title = (string) ($schedule[1][1] ?? '');
        if (! preg_match('/^Schedule\s+\w{3}\s+(\d{2}\/\d{2}\/\d{2})\s+to\s+\w{3}\s+(\d{2}\/\d{2}\/\d{2})$/i', $title, $range)
            || $range[1] !== date('d/m/y', strtotime($dateValues[0])) || $range[2] !== date('d/m/y', strtotime(end($dateValues)))) {
            throw new RuntimeException('Judul periode Schedule tidak cocok dengan kolom tanggal.');
        }

        $shiftHeaders = $shiftSheet[3] ?? [];
        if ([$shiftHeaders[1] ?? '', $shiftHeaders[2] ?? '', $shiftHeaders[3] ?? '', $shiftHeaders[4] ?? '', $shiftHeaders[5] ?? '']
            !== ['Name', 'Work Start', 'Work End', 'Break start', 'Break end']) {
            throw new RuntimeException('Header Shift baris 3 tidak sesuai.');
        }
        $shifts = [];
        foreach ($shiftSheet as $n => $r) {
            if ($n <= 3 || empty($r[1])) {
                continue;
            }
            $key = trim((string) $r[1]);
            if (isset($shifts[$key])) {
                throw new RuntimeException('Nama shift duplikat.');
            }
            $code = preg_split('/\s*\|\s*/', $key, 2)[0];
            if (isset($shifts[$code])) {
                throw new RuntimeException('Kode shift sumber duplikat.');
            }
            if (! $this->time((string) ($r[2] ?? '')) || ! $this->time((string) ($r[3] ?? ''))) {
                throw new RuntimeException('Jam pada lembar Shift tidak valid.');
            }
            $shifts[$code] = ['kode' => $code, 'nama' => $key, 'mulai' => $r[2] ?? '', 'selesai' => $r[3] ?? '',
                'istirahat_mulai' => $r[4] ?? '', 'istirahat_selesai' => $r[5] ?? ''];
        }
        $people = [];
        foreach ($schedule as $n => $r) {
            if ($n <= 3) {
                continue;
            }
            $hasData = array_filter($r, fn ($value) => $value !== '') !== [];
            if (! isset($r[1]) || $r[1] === '') {
                if ($hasData) {
                    throw new RuntimeException("ID Talenta Schedule baris $n kosong.");
                }

                continue;
            }
            $id = (string) $r[1];
            if (strlen($id) > 64 || strlen(trim((string) ($r[2] ?? ''))) > 120) {
                throw new RuntimeException('ID atau nama karyawan terlalu panjang.');
            }
            if (trim((string) ($r[2] ?? '')) === '') {
                throw new RuntimeException('Nama karyawan Schedule kosong.');
            }
            if (isset($people[$id])) {
                throw new RuntimeException('ID Talenta duplikat pada Schedule.');
            }
            $cells = [];
            foreach ($dates as $col => $date) {
                $value = trim((string) ($r[$col] ?? ''));
                if ($value === '') {
                    $cells[] = ['tanggal' => $date, 'kosong' => true];

                    continue;
                }
                if (! preg_match('/^\s*([^\r\n]+?)\s*\R\s*((?:[01]\d|2[0-3]):[0-5]\d)\s*-\s*((?:[01]\d|2[0-3]):[0-5]\d)\s*$/u', $value, $m)
                    || ! $this->time($m[2]) || ! $this->time($m[3])) {
                    throw new RuntimeException("Format sel Schedule baris $n kolom $col tidak valid.");
                }
                $sourceCode = trim($m[1]);
                if (strlen($sourceCode) > 32) {
                    throw new RuntimeException("Kode shift baris $n terlalu panjang.");
                }
                $sourceDef = $shifts[$sourceCode] ?? null;
                $cells[] = ['tanggal' => $date, 'shift_sumber' => $sourceCode, 'mulai' => $m[2], 'selesai' => $m[3],
                    'shift_sumber_valid' => ! is_array($sourceDef) || ($sourceDef['mulai'] === $m[2] && $sourceDef['selesai'] === $m[3])];
            }
            $people[] = ['talenta_id' => $id, 'nama' => trim((string) ($r[2] ?? '')), 'cells' => $cells];
        }
        if ($people === []) {
            throw new RuntimeException('Schedule tidak memiliki data karyawan.');
        }

        return ['tanggal_dari' => min($dates), 'tanggal_sampai' => max($dates), 'shifts' => array_values($shifts), 'people' => $people];
    }

    private function time(string $time): bool
    {
        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
    }
}
