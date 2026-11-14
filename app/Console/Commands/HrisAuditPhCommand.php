<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Console\Command;

/**
 * `php artisan hris:audit-ph` — READ-ONLY report of PH earned under the old
 * rule (a holiday MASUK alone, before 10 Nov 2026) or without an expiry.
 * It lists two kinds of rows and writes nothing: no fix option on purpose,
 * HR corrects each row through the normal adjust / koreksi-kedaluwarsa flow.
 *
 *   TANPA_PULANG    KETUKAN_LIBUR earn whose user/date has no VALID PULANG
 *   TANPA_KEDALUWARSA  PH earn row whose kedaluwarsa is NULL (imports)
 */
final class HrisAuditPhCommand extends Command
{
    protected $signature = 'hris:audit-ph {--dari= : Earn date from, YYYY-MM-DD} {--sampai=2026-11-09 : Earn date up to, YYYY-MM-DD}';

    protected $description = 'Laporan baca-saja: PH hasil aturan lama (tanpa PULANG VALID) dan PH tanpa kedaluwarsa';

    public function handle(): int
    {
        $dari = trim((string) $this->option('dari'));
        $sampai = trim((string) $this->option('sampai'));
        if (($dari !== '' && PunchRules::tglValid($dari) === '') || ($sampai !== '' && PunchRules::tglValid($sampai) === '')) {
            $this->error('--dari dan --sampai harus YYYY-MM-DD.');

            return self::FAILURE;
        }

        $earn = HrisSaldoMutasi::query()->where('jenis', 'PH')->where('delta', '>', 0)
            ->whereColumn('batch_id', 'id')
            ->when($dari !== '', fn ($q) => $q->where('tanggal', '>=', $dari))
            ->when($sampai !== '', fn ($q) => $q->where('tanggal', '<=', $sampai))
            ->orderBy('tanggal')->orderBy('user_id')->get();

        $ketukanLibur = $earn->where('sumber_tipe', 'KETUKAN_LIBUR');
        $adaPulang = [];
        if ($ketukanLibur->isNotEmpty()) {
            $pulang = HrisKetukan::query()->where('arah', 'PULANG')->where('status', 'VALID')
                ->whereIn('user_id', $ketukanLibur->pluck('user_id')->unique()->all())
                ->get(['user_id', 'tanggal_kerja']);
            foreach ($pulang as $p) {
                $adaPulang[$p->user_id.'|'.substr((string) $p->tanggal_kerja, 0, 10)] = true;
            }
        }

        $rows = [];
        foreach ($earn as $e) {
            $tanggal = $e->tanggal->format('Y-m-d');
            $temuan = [];
            if ($e->sumber_tipe === 'KETUKAN_LIBUR' && ! isset($adaPulang[(string) $e->sumber_id])) {
                $temuan[] = 'TANPA_PULANG';
            }
            if ($e->kedaluwarsa === null) {
                $temuan[] = 'TANPA_KEDALUWARSA';
            }
            foreach ($temuan as $t) {
                $rows[] = [$t, $e->id, $e->user_id, $tanggal, (int) $e->delta, (string) $e->sumber_tipe.':'.(string) $e->sumber_id,
                    $e->kedaluwarsa?->format('Y-m-d') ?? '-'];
            }
        }

        if ($rows === []) {
            $this->info('Tidak ada temuan.');

            return self::SUCCESS;
        }
        $this->table(['Temuan', 'Mutasi', 'User', 'Tanggal', 'Delta', 'Sumber', 'Kedaluwarsa'], $rows);
        $this->line(count($rows).' temuan. Laporan ini tidak mengubah data.');

        return self::SUCCESS;
    }
}
