<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisError;
use Illuminate\Console\Command;

/**
 * `php artisan hris:dw-akun` — HRIS logins for Pekerja Harian (#427).
 *
 *  1. every AKTIF DW without a login gets one (random 6-digit PIN);
 *  2. every existing login's `aktif` is set to follow its DW's status (the
 *     login already refuses a DW that is no longer AKTIF; this keeps the HRIS
 *     account card honest). `--sinkron-status` does only this step.
 *
 * Dry run by default: it prints what it would do and writes nothing. Only
 * `--jalankan` writes. Idempotent: a second run finds nothing to do. The PINs
 * are printed once, at the end of a real run, to hand to HRD for WhatsApp; they
 * are stored nowhere else. Runs against whatever database .env points at.
 */
final class HrisDwAkunCommand extends Command
{
    protected $signature = 'hris:dw-akun
        {--jalankan : Actually create/update the logins (default: dry run, writes nothing)}
        {--sinkron-status : Only switch existing logins on/off to follow their DW status; never creates a login or a PIN}';

    protected $description = 'Create HRIS logins for active Pekerja Harian that have none (dry run unless --jalankan)';

    public function handle(HrisDwAkunService $akun): int
    {
        $jalan = (bool) $this->option('jalankan');
        $this->line($jalan ? 'MODE JALANKAN: akun akan dibuat.' : 'DRY RUN: tidak ada yang ditulis. Tambahkan --jalankan untuk menjalankan.');

        if ($this->option('sinkron-status')) {
            return $this->sinkron($akun, $jalan);
        }

        $baru = $akun->tanpaAkun();
        $this->info(count($baru).' DW aktif belum punya akun.');
        $hasil = [];
        $gagal = 0;
        foreach ($baru as $p) {
            $id = (string) $p['id'];
            if (! $jalan) {
                $rencana = $akun->rencanaLogin($id);
                $hasil[] = [$id, (string) $p['nama'], $rencana, '-'];

                continue;
            }
            try {
                $r = $akun->buatBilaBelumAda($id, 'artisan hris:dw-akun');
            } catch (HrisError $e) {
                $gagal++;
                $this->error("{$id} {$p['nama']}: {$e->getMessage()}");

                continue;
            }
            if ($r !== null) {
                $hasil[] = [$id, (string) $p['nama'], $r['login'], $r['pin']];
            }
        }
        if ($hasil !== []) {
            $this->table(['DW', 'Nama', 'Login', $jalan ? 'PIN (sekali ini saja)' : 'PIN'], $hasil);
        }

        return $this->sinkron($akun, $jalan) === self::SUCCESS && $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function sinkron(HrisDwAkunService $akun, bool $jalan): int
    {
        $selaras = $akun->selaraskan($jalan);
        $this->info(count($selaras).' akun '.($jalan ? 'disesuaikan' : 'akan disesuaikan').' dengan status DW-nya.');
        foreach ($selaras as $s) {
            $this->line("  {$s['dw_id']}: {$s['dari']} -> {$s['ke']}");
        }

        return self::SUCCESS;
    }
}
