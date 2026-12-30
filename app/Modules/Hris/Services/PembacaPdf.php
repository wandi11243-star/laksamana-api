<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Parser;

/**
 * smalot/pdfparser with a memory and time budget. CVs arrive from the public
 * website, and running out of memory cannot be caught in PHP: a small file that
 * unpacks into gigabytes would take the whole application down with it. The
 * budget is checked before each PDF object, so a heavy file throws instead.
 */
final class PembacaPdf extends Parser
{
    private const MAKS_HALAMAN = 20;

    private const MAKS_DETIK = 8;

    private const MAKS_MEMORI = 96 * 1024 * 1024;

    /** Largest single stream after unpacking. */
    private const MAKS_ALIRAN = 3 * 1024 * 1024;

    private readonly int $batasMemori;

    private readonly float $batasWaktu;

    private function __construct()
    {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(self::MAKS_ALIRAN);
        $config->setMaxNestingDepth(200);
        parent::__construct([], $config);

        $terpakai = memory_get_usage();
        $server = ini_parse_quantity((string) ini_get('memory_limit'));
        $jatah = $server > 0 ? min(self::MAKS_MEMORI, intdiv(max(0, $server - $terpakai), 2)) : self::MAKS_MEMORI;
        $this->batasMemori = $terpakai + $jatah;
        $this->batasWaktu = microtime(true) + self::MAKS_DETIK;
    }

    /**
     * Text of the first pages, at least up to $maksHuruf characters when there are that many.
     *
     * @throws \Throwable when the file is damaged, locked, or over the budget
     */
    public static function baca(string $bytes, int $maksHuruf): string
    {
        $pembaca = new self;
        $teks = '';
        foreach (array_slice($pembaca->parseContent($bytes)->getPages(), 0, self::MAKS_HALAMAN) as $halaman) {
            $pembaca->cekBatas();
            $teks .= $halaman->getText()."\n";
            if (strlen($teks) >= $maksHuruf * 4) {
                break;
            }
        }

        return $teks;
    }

    protected function parseObject(string $id, array $structure, ?Document $document)
    {
        $this->cekBatas();
        parent::parseObject($id, $structure, $document);
    }

    private function cekBatas(): void
    {
        if (memory_get_usage() > $this->batasMemori || microtime(true) > $this->batasWaktu) {
            throw new \RuntimeException('PDF terlalu berat untuk dibaca.');
        }
    }
}
