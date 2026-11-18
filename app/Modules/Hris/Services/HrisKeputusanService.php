<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisPengajuan;
use Carbon\CarbonImmutable;

/**
 * Badge counts for the Kelola "Kotak keputusan": one cheap call instead of
 * the eleven list endpoints the web used to fan out. Every number reuses the
 * service behind the matching list endpoint (same gate, same scope, same
 * filters), so it equals what the inbox would list for the same caller.
 *
 * Each kind fails on its own: a 403 means the caller may not decide that kind
 * (0); any other failure is reported and the kind is null ("unknown").
 */
final class HrisKeputusanService
{
    public function __construct(
        private readonly HrisLingkup $lingkup,
        private readonly HrisAttendanceService $hadir,
        private readonly HrisRequestService $pengajuan,
        private readonly HrisKoreksiAbsenService $koreksi,
        private readonly HrisUbahShiftService $ubah,
        private readonly HrisProfilService $profil,
        private readonly HrisLemburService $lembur,
        private readonly HrisKlaimService $klaim,
        private readonly HrisDwDadakanService $dadakan,
        private readonly HrisDwKoreksiService $dwKoreksi,
    ) {}

    /**
     * @param  array<string,mixed>  $me  whoami-shaped identity
     * @param  int|null  $nowMs  clock override for tests
     * @return array{absen:?int,koreksi:?int,pengajuan:?int,ubah:?int,profil:?int,lembur:?int,klaim:?int,dw_dadakan:?int,dw_koreksi:?int,total:int}
     */
    public function jumlah(array $me, ?int $nowMs = null): array
    {
        // "This month" and "last month" in WIB, like the run months of lembur/klaim.
        $ini = CarbonImmutable::createFromFormat('!Y-m-d', PunchRules::tglWib($nowMs ?? PunchRules::ms()))->startOfMonth();
        $bulan = [$ini->subMonthNoOverflow()->format('Y-m'), $ini->format('Y-m')];

        $out = [
            'absen' => $this->hitung(fn () => $this->hadir->hitungQueue($this->lingkup->queueScope($me))),
            'koreksi' => $this->hitung(fn () => $this->koreksi->hitungMenungguHr($me)),
            'pengajuan' => $this->hitung(fn () => $this->pengajuan->hitung(
                $this->lingkup->scopeUsers($me, null), [HrisPengajuan::MENUNGGU, HrisPengajuan::MENUNGGU_HRD])),
            'ubah' => $this->hitung(fn () => $this->ubah->hitungAntreanHr($me)),
            'profil' => $this->hitung(fn () => $this->profil->hitungMenunggu($me)),
            'lembur' => $this->hitung(fn () => $this->lembur->hitungMenunggu($me, $bulan)),
            'klaim' => $this->hitung(fn () => $this->klaim->hitungMenunggu($me, $bulan)),
            // Only HRD sees (and validates) the dadakan punches of Pekerja Harian; 0 for everyone else.
            'dw_dadakan' => $this->hitung(fn () => $this->dadakan->hitungMenunggu($me, $nowMs)),
            // Same for the attendance corrections of Pekerja Harian.
            'dw_koreksi' => $this->hitung(fn () => $this->dwKoreksi->hitungMenunggu($me)),
        ];
        $out['total'] = (int) array_sum(array_filter($out, fn ($v) => $v !== null));

        return $out;
    }

    private function hitung(callable $fn): ?int
    {
        try {
            return (int) $fn();
        } catch (HrisError $e) {
            if ($e->status === 403) {
                return 0;
            }
            report($e);

            return null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
