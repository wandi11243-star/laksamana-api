<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Hris\Services\HrisDwKehadiranService;
use Illuminate\Console\Command;

/**
 * `php artisan hris:dw-kehadiran [--cek]` — the Pekerja Harian attendance job
 * (#427 phase 2). For approved assignments whose shift end plus the late
 * window has passed it marks ALFA where the DW never punched in (hadir empty
 * and untouched by a person) and flags a MASUK with no PULANG as `lupa_pulang`.
 * Idempotent, never touches a manual kehadiran, and does nothing until the
 * `absenDw` setting has a start date. `--cek` prints what would change and
 * writes nothing. Scheduled every five minutes in routes/console.php.
 */
final class HrisDwKehadiranCommand extends Command
{
    protected $signature = 'hris:dw-kehadiran {--cek : Tampilkan saja, jangan menulis}';

    protected $description = 'Absen pekerja harian: ALFA otomatis bagi yang tidak masuk, tandai lupa pulang';

    public function handle(HrisDwKehadiranService $dw): int
    {
        $cek = (bool) $this->option('cek');
        $hasil = $dw->proses($cek);
        if (! $hasil['aktif']) {
            $this->line('Absen DW belum aktif (absenDw.mulai kosong): tidak ada yang diproses.');

            return self::SUCCESS;
        }
        $awalan = $cek ? '[cek] ' : '';
        foreach ($hasil['alfa'] as $a) {
            $this->line("{$awalan}ALFA  {$a['tgl']} {$a['mulai']}-{$a['selesai']} DW {$a['dw_id']} ajuan {$a['ajuan_id']}");
        }
        foreach ($hasil['lupa_pulang'] as $a) {
            $this->line("{$awalan}LUPA PULANG  {$a['tgl']} {$a['mulai']}-{$a['selesai']} DW {$a['dw_id']} ajuan {$a['ajuan_id']}");
        }
        $this->info($awalan.'ALFA: '.count($hasil['alfa']).', lupa pulang: '.count($hasil['lupa_pulang']).'.');

        return self::SUCCESS;
    }
}
