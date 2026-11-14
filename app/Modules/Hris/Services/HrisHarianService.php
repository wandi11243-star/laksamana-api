<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPengumuman;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Jadwal\Services\JadwalService;
use Carbon\Carbon;

/**
 * The daily HRIS jobs (L3–L4, L1 transition), run by `hris:harian` from the
 * scheduler (routes/console.php; the owner installs the cPanel cron):
 *
 *   - beriPhHarian: +1 PH for every MASUK and PULANG VALID on a calendar holiday
 *     (idempotent per user+date; also backfills punches decided VALID late).
 *   - hanguskanPh: expiry rows for PH batches past kedaluwarsa.
 *   - syncCutiJadwalLama: deduct approved CUTI from the old Jadwal panel.
 */
final class HrisHarianService
{
    public function __construct(
        private readonly HrisBalanceService $saldo,
        private readonly HrisCalendar $calendar,
        private readonly HrisRequestService $pengajuan,
        private readonly HrisAuditService $audit,
        private readonly JadwalService $jadwal,
        private readonly HrisSettingsService $settings,
    ) {}

    /** @return array{diberi:int} */
    public function beriPhHarian(?string $today = null): array
    {
        $today = PunchRules::tglValid($today ?? PunchRules::tglWib(PunchRules::ms()));
        if ($today === '') {
            throw new HrisError('validation_failed', 'Tanggal harus YYYY-MM-DD.', 422);
        }
        $dari = date('Y-m-d', strtotime($today.' -8 days'));
        // A punch can be decided long after its work date (queue, koreksi), so
        // the scan covers recent work dates AND any VALID punch decided in the
        // same window. Re-runs stay harmless: the KETUKAN_LIBUR key is unique.
        $sejak = Carbon::parse($dari, 'Asia/Jakarta')->startOfDay()->getTimestamp() * 1000;
        $calon = HrisKetukan::query()->whereIn('arah', ['MASUK', 'PULANG'])->where('status', 'VALID')
            ->where(fn ($q) => $q->whereBetween('tanggal_kerja', [$dari, $today])->orWhere('diputus_at', '>=', $sejak))
            ->get(['user_id', 'tanggal_kerja']);
        $diberi = 0;
        $dilihat = [];
        foreach ($calon as $m) {
            $tanggal = substr((string) $m->tanggal_kerja, 0, 10);
            $key = $m->user_id.'|'.$tanggal;
            if (isset($dilihat[$key])) {
                continue;
            }
            $dilihat[$key] = true;
            $valid = HrisKetukan::query()->where('user_id', $m->user_id)->where('tanggal_kerja', $tanggal)
                ->where('status', 'VALID')->pluck('arah')->all();
            if (! in_array('MASUK', $valid, true) || ! in_array('PULANG', $valid, true)
                || ! $this->calendar->isHoliday($tanggal)) {
                continue;
            }
            $sudah = HrisSaldoMutasi::query()->where('sumber_tipe', 'KETUKAN_LIBUR')
                ->where('sumber_id', $key)->exists();
            $this->saldo->earn($m->user_id, 'PH', 1, 'KETUKAN_LIBUR', $key, $tanggal,
                HrisBalanceService::tambahBulan($tanggal, 3),
                'Kerja hari libur '.$tanggal);
            if (! $sudah) {
                $diberi++;
            }
        }
        $this->audit->record('scheduler', 'ph_harian', 'hris_saldo_mutasi', $today, ['diberi' => $diberi]);

        return ['diberi' => $diberi];
    }

    public function umumkanRoster(?string $today = null): array
    {
        $today = PunchRules::tglValid($today ?? PunchRules::tglWib(PunchRules::ms()));
        $startDay = (int) $this->settings->get('rosterHariMulai', 20);
        $day = (int) substr($today, 8, 2);
        if ($day < $startDay) {
            return ['dibuat' => false];
        }
        $bulan = substr($today, 0, 7);
        $deadline = date('Y-m-t', strtotime($bulan.'-01'));
        if ($today > $deadline) {
            return ['dibuat' => false];
        }
        $target = date('Y-m', strtotime($bulan.'-01 +1 month'));
        $namaBulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $judul = 'Roster '.$namaBulan[(int) date('n', strtotime($target.'-01'))].' '.date('Y', strtotime($target.'-01')).' dibuka';
        if (HrisPengumuman::query()->where('judul', $judul)->whereNull('deleted_at')->exists()) {
            return ['dibuat' => false];
        }
        $p = HrisPengumuman::query()->create(['author_id' => 'scheduler', 'author_name' => 'HRIS', 'judul' => $judul,
            'isi' => "Isi roster tim di Kelola → Roster, lalu Tandai selesai. Tenggat {$deadline}. HR akan menindaklanjuti setelah tenggat.",
            'audience_all' => true, 'status' => 'published', 'published_at' => now(), 'created_by' => null, 'updated_by' => null]);
        $this->audit->record('scheduler', 'roster_bulan_diumumkan', 'hris_pengumuman', $p->id, ['bulan' => $target, 'tenggat' => $deadline]);

        return ['dibuat' => true, 'bulan' => $target, 'id' => (string) $p->id];
    }

    /** @return array{hangus:int,baris:int} */
    public function hanguskanPh(?string $today = null): array
    {
        $today = PunchRules::tglValid($today ?? PunchRules::tglWib(PunchRules::ms()));
        $out = $this->saldo->hanguskan($today);
        $this->audit->record('scheduler', 'ph_hangus', 'hris_saldo_mutasi', $today, $out);

        return $out;
    }

    /** @return array{dipakai:int,terlewat:array<int,string>} */
    public function syncCutiJadwalLama(): array
    {
        $out = $this->pengajuan->syncCutiJadwalLama();
        $this->audit->record('scheduler', 'cuti_jadwal_lama', 'hris_saldo_mutasi', '', $out);

        return $out;
    }

    /**
     * Jadwal write-back reconciliation: approval writes roster cells on the
     * legacy Jadwal connection OUTSIDE the core transaction (two databases
     * cannot share one), so a core commit failure after the cells are
     * written leaves approved requests without cells. Missing cells are
     * reported to the audit trail for HR to re-decide; only a fully absent
     * cell counts (heads may legitimately re-edit a written cell).
     *
     * @return array{diperiksa:int,hilang:array<int,string>}
     */
    public function rekonsiliasiJadwal(?string $today = null): array
    {
        $today = PunchRules::tglValid($today ?? PunchRules::tglWib(PunchRules::ms()));
        $dari = date('Y-m-d', strtotime($today.' -60 days'));
        $rows = HrisPengajuan::query()->where('status', 'DISETUJUI')
            ->where('tgl_mulai', '<=', $today)->where('tgl_selesai', '>=', $dari)->get();
        $hilang = [];
        $diperiksa = 0;
        foreach ($rows as $row) {
            $diperiksa++;
            try {
                $sel = $this->jadwal->shiftRange($row->user_id,
                    Carbon::parse($row->tgl_mulai)->format('Y-m-d'),
                    Carbon::parse($row->tgl_selesai)->format('Y-m-d'))['rows'] ?? [];
            } catch (\Throwable) {
                continue; // roster unreadable: the next run retries
            }
            $ada = [];
            foreach ($sel as $s) {
                $ada[(string) ($s['d'] ?? '')] = true;
            }
            $d = Carbon::parse($row->tgl_mulai);
            $akhir = Carbon::parse($row->tgl_selesai);
            while ($d->lte($akhir)) {
                if (! isset($ada[$d->format('Y-m-d')])) {
                    $hilang[] = $row->user_id.'|'.$d->format('Y-m-d').'|'.$row->id;
                }
                $d = $d->addDay();
            }
        }
        if ($hilang !== []) {
            $this->audit->record('scheduler', 'jadwal_sel_hilang', 'hris_pengajuan', $today,
                ['hilang' => array_values(array_slice($hilang, 0, 50))]);
        }

        return ['diperiksa' => $diperiksa, 'hilang' => $hilang];
    }

    /** Earn PH when a VALID punch completes a VALID holiday MASUK/PULANG pair. */
    public function syncPhForKetukan(string $id): void
    {
        $m = HrisKetukan::query()->find(trim($id));
        if (! $m || ! in_array($m->arah, ['MASUK', 'PULANG'], true) || $m->status !== 'VALID') {
            return;
        }
        $pasangan = $m->arah === 'MASUK' ? 'PULANG' : 'MASUK';
        if (! HrisKetukan::query()->where('user_id', $m->user_id)
            ->where('tanggal_kerja', $m->tanggal_kerja)->where('arah', $pasangan)
            ->where('status', 'VALID')->exists() || ! $this->calendar->isHoliday($m->tanggal_kerja)) {
            return;
        }
        $this->saldo->earn($m->user_id, 'PH', 1, 'KETUKAN_LIBUR',
            $m->user_id.'|'.$m->tanggal_kerja, $m->tanggal_kerja,
            HrisBalanceService::tambahBulan($m->tanggal_kerja, 3),
            'Kerja hari libur '.$m->tanggal_kerja);
    }

    /**
     * Monthly leave allotment: +N days CUTI on the 1st of each month
     * for KONTRAK and TETAP employees past probation, starting from cutiBulananMulai.
     * Backfills missed months up to the current month.
     *
     * @return array{diberi:int}
     */
    public function beriCutiBulanan(?string $today = null): array
    {
        $today = PunchRules::tglValid($today ?? PunchRules::tglWib(PunchRules::ms()));
        if ($today === '') {
            throw new HrisError('validation_failed', 'Tanggal harus YYYY-MM-DD.', 422);
        }

        $aktif = (bool) $this->settings->get('cutiBulananAktif', false);
        $mulai = (string) $this->settings->get('cutiBulananMulai', '');
        $hariPerBulan = (int) $this->settings->get('cutiHariPerBulan', 1);

        if (! $aktif || $mulai === '' || ! preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', $mulai)) {
            return ['diberi' => 0];
        }

        $bCur = substr($today, 0, 7);
        if ($bCur < $mulai) {
            return ['diberi' => 0];
        }

        $months = [];
        $cursor = Carbon::parse($mulai.'-01');
        $end = Carbon::parse($bCur.'-01');
        while ($cursor->lte($end)) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->addMonth();
        }

        $karyawanList = HrisKaryawan::query()
            ->whereRaw('UPPER(status_kerja) IN (?, ?)', ['KONTRAK', 'TETAP'])
            ->get();
        // The daily job walks every month since the start: read what exists
        // once, and only touch the ledger for what is actually missing.
        $sudah = array_flip(HrisSaldoMutasi::query()->where('sumber_tipe', 'CUTI_BULANAN')
            ->pluck('sumber_id')->map(fn ($id) => (string) $id)->all());

        $diberi = 0;
        foreach ($months as $b) {
            $b01 = $b.'-01';
            foreach ($karyawanList as $k) {
                $keluar = $k->tanggal_keluar?->format('Y-m-d');
                if ($keluar !== null && $keluar < $b01) {
                    continue;
                }
                // Past probation, or from the join date for someone hired without one.
                $awalHak = $k->akhir_percobaan?->format('Y-m-d') ?? $k->tanggal_gabung?->format('Y-m-d');
                if ($awalHak === null || $b01 <= $awalHak) {
                    continue;
                }
                $uid = (string) $k->user_id;
                $sumberId = $uid.':'.$b;
                if (isset($sudah[$sumberId])) {
                    continue;
                }
                $this->saldo->earn($uid, 'CUTI', $hariPerBulan, 'CUTI_BULANAN', $sumberId, $b01, null, 'Jatah cuti bulanan '.$b);
                $diberi++;
            }
        }

        if ($diberi > 0) {
            $this->audit->record('scheduler', 'cuti_bulanan', 'hris_saldo_mutasi', $today, ['diberi' => $diberi]);
        }

        return ['diberi' => $diberi];
    }
}
