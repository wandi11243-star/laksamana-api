<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Teks;

/**
 * Payslip ESS + payroll report (Task 6): thin readers over the frozen Task 5
 * snapshots — this service owns no money keys, it only gates and shapes.
 *
 *   slip    every user opens their own row; HR and Finance may open anyone's
 *           (payroll for a person who already left still needs a slip), others
 *           asking for another id get 403; a missing month or row reads null
 *           instead of guessing a name.
 *   laporan HR-only month report: division exact-match filter, unmapped
 *           users under "—", row totals via the run service so signed rapel
 *           and slip bonus stay covered.
 *
 * Opening either is audited with ids only, never rupiah nominals.
 */
final class HrisSlipService
{
    public function __construct(
        private readonly HrisPayrollRunService $run,
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
        private readonly JadwalService $jadwal,
    ) {}

    /**
     * Frozen slip of the caller, or of anyone when the caller is HR/Finance
     * (they handle payroll for people who may already have left). Anyone
     * else asking for another user_id is refused (403) — no peeking.
     */
    public function slip(array $me, string $bulan, ?string $userId): ?array
    {
        $bulan = HrisPayrollRunService::bulanValid($bulan);
        $saya = trim((string) ($me['id'] ?? ''));
        $uid = ($userId !== null && trim($userId) !== '') ? trim($userId) : $saya;
        if ($saya === '') {
            throw new HrisError('forbidden', 'Slip hanya bisa dibuka pemiliknya.', 403);
        }
        if ($uid !== $saya && ! $this->lingkup->isHr($me) && ! $this->lingkup->isFinance($me)) {
            throw new HrisError('forbidden', 'Slip hanya bisa dibuka pemiliknya.', 403);
        }
        $isi = $this->run->slipBeku($bulan, $uid);
        $this->audit->record(Teks::s($me['name'] ?? ''), 'slip_dibuka',
            'hris_payroll_slip', $bulan, ['bulan' => $bulan, 'user_id' => $uid]);

        return $isi;
    }

    /**
     * Month report over the frozen snapshot. HR or Finance; exact division
     * filter, users outside the roster map to "—".
     */
    public function laporan(array $me, string $bulan, ?string $divisi): array
    {
        $this->lingkup->assertHrAtauFinance($me, 'Laporan payroll');
        $bulan = HrisPayrollRunService::bulanValid($bulan);
        $filter = ($divisi !== null && trim($divisi) !== '') ? trim($divisi) : null;
        $peta = $this->petaDivisi();

        $baris = [];
        $total = 0;
        foreach ($this->run->daftarSlipBeku($bulan) as $row) {
            $uid = $row['user_id'];
            $asal = $peta[$uid] ?? '—';
            if ($filter !== null && $asal !== $filter) {
                continue;
            }
            $t = HrisPayrollRunService::totalLaporan($row['isi']);
            $baris[] = ['user_id' => $uid,
                'nama' => (string) ($row['isi']['nama'] ?? $uid),
                'divisi' => $asal, 'total' => $t];
            $total += $t;
        }
        usort($baris, fn ($a, $b) => strcmp((string) $a['user_id'], (string) $b['user_id']));

        $this->audit->record(Teks::s($me['name'] ?? ''), 'laporan_dibuka',
            'hris_payroll_run', $bulan, ['bulan' => $bulan, 'divisi' => $filter ?? '']);

        return ['bulan' => $bulan, 'divisi' => $filter, 'baris' => $baris,
            'jumlah_orang' => count($baris), 'total' => $total];
    }

    /** @return array<string,string> user_id → exact division name */
    private function petaDivisi(): array
    {
        $out = [];
        try {
            foreach ($this->jadwal->rosterWithDivisi() as $r) {
                $r = (array) $r;
                $uid = trim((string) ($r['id'] ?? $r['user_id'] ?? ''));
                if ($uid === '') {
                    continue;
                }
                $div = trim((string) ($r['divisi'] ?? ''));
                $out[$uid] = $div !== '' ? $div : '—';
            }
        } catch (\Throwable) {
            // Unreadable roster: everyone reports as unmapped.
        }

        return $out;
    }
}
