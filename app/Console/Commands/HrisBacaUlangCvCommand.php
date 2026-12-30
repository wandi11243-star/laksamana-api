<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Hris\Services\HrisLamaranService;
use Illuminate\Console\Command;

/**
 * `php artisan hris:baca-ulang-cv`: read the stored PDF and Word CVs again,
 * for applications saved while the readers returned nothing or glued lines.
 *
 * Dry run by default; only `--jalankan` writes. Idempotent. Prints counts only,
 * never names or CV text. Runs against whatever database .env points at.
 */
final class HrisBacaUlangCvCommand extends Command
{
    protected $signature = 'hris:baca-ulang-cv
        {--jalankan : Actually save the new text (default: dry run, writes nothing)}';

    protected $description = 'Read stored PDF and Word CVs again and save the text found (dry run unless --jalankan)';

    public function handle(HrisLamaranService $lamaran): int
    {
        $jalan = (bool) $this->option('jalankan');
        $this->line($jalan ? 'MODE JALANKAN: teks CV akan disimpan.' : 'DRY RUN: tidak ada yang ditulis. Tambahkan --jalankan untuk menjalankan.');
        $h = $lamaran->bacaUlangCv($jalan);
        $this->info("{$h['diperiksa']} CV diperiksa, {$h['diperbarui']} ".($jalan ? 'diperbarui' : 'akan diperbarui')
            .", {$h['tanpa_teks']} tetap tanpa teks (foto, pindaian, terkunci, atau berkas hilang).");

        return self::SUCCESS;
    }
}
