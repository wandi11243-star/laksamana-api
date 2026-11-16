<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Hris\Services\HrisHarianService;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisKontrakService;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Console\Command;

/**
 * `php artisan hris:harian` — the daily HRIS jobs (B2 + B5): PH for holiday
 * work, PH expiry, the CUTI catch-up from the old Jadwal panel, and
 * Kandidat retention cleanup, and Karyawan exits whose date has come (E9). Idempotent, so a missed day backfills on the
 * next run. Wired to the scheduler in routes/console.php; the owner
 * installs the cPanel cron (`* * * * * php artisan schedule:run`).
 */
final class HrisHarianCommand extends Command
{
    protected $signature = 'hris:harian';

    protected $description = 'PH harian, PH hangus, cuti bulanan, sinkron cuti Jadwal lama, rekonsiliasi sel Jadwal, retensi kandidat, karyawan keluar';

    public function handle(HrisHarianService $harian, HrisLamaranService $lamaran, HrisKaryawanService $karyawan, HrisKontrakService $kontrak): int
    {
        $ph = $harian->beriPhHarian();
        $this->line('PH diberi: '.$ph['diberi']);
        $hangus = $harian->hanguskanPh();
        $this->line('PH hangus: '.$hangus['hangus'].' ('.$hangus['baris'].' baris)');
        $cutiBulanan = $harian->beriCutiBulanan();
        $this->line('Cuti bulanan diberi: '.$cutiBulanan['diberi']);
        $cuti = $harian->syncCutiJadwalLama();
        $this->line('Cuti Jadwal lama dipakai: '.$cuti['dipakai']);
        if ($cuti['terlewat'] !== []) {
            $this->warn('Terlewat (saldo kurang): '.implode(', ', $cuti['terlewat']));
        }
        $rek = $harian->rekonsiliasiJadwal();
        $this->line('Pengajuan DISETUJUI diperiksa: '.$rek['diperiksa']);
        if ($rek['hilang'] !== []) {
            $this->warn('Sel Jadwal hilang: '.implode(', ', array_slice($rek['hilang'], 0, 10)));
        }
        $hapus = $lamaran->hapusKedaluwarsa(PunchRules::tglWib(PunchRules::ms()));
        $this->line('Kandidat kedaluwarsa dihapus: '.$hapus);
        $keluar = $karyawan->prosesKeluar(PunchRules::tglWib(PunchRules::ms()), 'hris:harian');
        $this->line('Karyawan keluar dinonaktifkan: '.$keluar);
        $sinkron = $kontrak->sinkronHarian(PunchRules::tglWib(PunchRules::ms()), 'hris:harian');
        $this->line('Karyawan disinkronkan dari kontrak: '.$sinkron);
        $roster = $harian->umumkanRoster();
        $this->line('Pengumuman roster: '.(! empty($roster['dibuat']) ? 'dibuat untuk '.$roster['bulan'] : 'tidak ada'));
        $this->info('Selesai.');

        return self::SUCCESS;
    }
}
