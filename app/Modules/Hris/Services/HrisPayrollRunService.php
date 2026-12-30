<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisKontrak;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPayrollRapel;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Hris\Models\HrisUbahShift;
use App\Support\Teks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Monthly payroll runs (Task 5): HR drafts; HR, Finance and the owner approve
 * in parallel and the third approval locks.
 *
 *   susun  HR drafts from structures + approved overtime/claims + per-line
 *          attendance (manual defaults 26/26; auto-pull from punches is NOT
 *          built — TODO: pull hadir from HrisKetukan once the rekap shape
 *          is stable) + stored rapel + THR window, and fingerprints the
 *          inputs as sidik_draf.
 *   setuju one call approves ONE peran (hr | finance | owner) and binds the
 *          client's sidik to the stored sidik_draf. Any order. The drafter
 *          may approve as hr but not as finance/owner. The third approval
 *          locks in the same transaction (see kunciDalam); if a lock
 *          precondition fails the approval is rolled back with it.
 *          Any later susun with different inputs, or a kembalikan, voids
 *          ALL approvals (persetujuan_gugur / draf_dikembalikan audit).
 *   kunciDalam the lock itself: refused while the overtime/claim queue is
 *          non-empty (422), writing ONE immutable snapshot row per (run, user).
 *   rapel  a signed correction for month N that pays out in month N+1; a
 *          locked target month refuses it (history is never edited).
 *   bank / export read the frozen snapshot only — never a live preview.
 *
 * Money math lives in the Task 1 engine; every rate comes from pengaturan
 * (Task 2 owns the document) and is passed explicitly — no hard-coded
 * rupiah, rates, or day counts here. Audit rows carry ids and codes only,
 * never rupiah nominals.
 */
final class HrisPayrollRunService
{
    /** Standard working month when pengaturan has none (overridable per line). */
    private const HADIR_DEFAULT = 26;

    /** The three approvals a run needs before it locks. */
    private const PERAN = ['hr', 'finance', 'owner'];

    public function __construct(
        private readonly HrisPayrollStrukturService $pengaturan,
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
        private readonly AccountRepository $users,
        private readonly HrisRekapAbsensiService $rekap,
        private readonly HrisMealService $makan,
        private readonly HrisBalanceService $saldo,
        private readonly HrisSettingsService $settings,
    ) {}

    // ------------------------------------------------------------------- baca

    /**
     * Read one month without writing anything. HR or Finance. Locked months serve
     * the frozen snapshot; open months a live computation from the stored
     * inputs, with draf_berubah flagging that it no longer matches the stored
     * fingerprint (a lock would refuse until HR re-drafts). No run yet reads
     * as status BELUM, computed from empty inputs.
     */
    public function baca(array $me, string $bulan): array
    {
        $this->lingkup->assertHrAtauFinance($me, 'Membaca run payroll');
        $bulan = self::bulanValid($bulan);
        $run = HrisPayrollRun::query()->where('bulan', $bulan)->first();
        $this->audit->record(Teks::s($me['name'] ?? ''), 'run_dibuka', 'hris_payroll_run', $bulan, ['bulan' => $bulan]);

        if ($run && strtoupper((string) $run->status) === 'TERKUNCI') {
            $baris = array_map(fn (array $s) => $s['isi'], $this->daftarSlipBeku($bulan));

            return $this->bentukRun($run, $me) + ['baris' => $baris,
                'total_thp' => array_sum(array_map(fn (array $b) => (int) ($b['thp'] ?? 0), $baris)),
                'jumlah_baris' => count($baris), 'hadir_otomatis' => true,
                'peringatan' => ['tanpa_struktur' => [], 'pergantian_gaji' => []], 'prasyarat' => [], 'keluar_bulan_ini' => [],
                'pencairan_cuti' => [],
                'draf_berubah' => false, 'masukan' => $this->masukanTampil($run)];
        }

        $masukan = $run && is_array($run->masukan) ? $run->masukan : ['baris' => [], 'hari_raya' => ''];
        $draf = $this->hitungDraf($bulan, $masukan, $this->pengaturan->pengaturan());
        $kepala = $run ? $this->bentukRun($run, $me) : ['bulan' => $bulan, 'status' => 'BELUM', 'sidik_draf' => '',
            'disetujui_finance' => false, 'disetujui_finance_oleh' => '', 'catatan_finance' => '', 'kunci_oleh' => '',
            'persetujuan' => ['hr' => null, 'finance' => null, 'owner' => null], 'peran_saya' => []];

        return $kepala + ['baris' => $draf['baris'], 'total_thp' => $draf['total_thp'],
            'jumlah_baris' => count($draf['baris']), 'hadir_otomatis' => true,
            'peringatan' => $draf['peringatan'], 'prasyarat' => $this->prasyarat($bulan, $draf),
            'keluar_bulan_ini' => $this->keluarBulanIni($bulan, $masukan),
            'pencairan_cuti' => $this->pencairanCuti($bulan, $masukan),
            'draf_berubah' => $run !== null && (string) $run->sidik_draf !== $draf['sidik'],
            'masukan' => $run ? $this->masukanTampil($run) : ['baris' => [], 'hari_raya' => '']];
    }

    /**
     * Twelve months of one year for the month picker. HR or Finance. Totals
     * come from frozen slips only: an open draft is computed when its own
     * month is opened, so here it carries a status and no figures.
     */
    public function tahun(array $me, int $tahun): array
    {
        $this->lingkup->assertHrAtauFinance($me, 'Membaca ringkasan payroll');
        $runs = HrisPayrollRun::query()->where('bulan', 'like', $tahun.'-%')->get()->keyBy('bulan');
        $slips = HrisPayrollSlip::query()
            ->whereIn('run_id', $runs->filter(fn (HrisPayrollRun $r) => strtoupper((string) $r->status) === 'TERKUNCI')->pluck('id'))
            ->get(['run_id', 'isi'])->groupBy('run_id');

        $bulan = [];
        $total = 0;
        for ($i = 1; $i <= 12; $i++) {
            $kunci = sprintf('%04d-%02d', $tahun, $i);
            $run = $runs->get($kunci);
            $status = $run ? strtoupper((string) $run->status) : 'BELUM';
            $baris = ['bulan' => $kunci, 'status' => $status, 'jumlah_orang' => null, 'total_thp' => null,
                'dari_talenta' => (bool) $run && is_array($run->masukan)
                    && ($run->masukan['sumber'] ?? '') === HrisGajiTalentaService::SUMBER];
            if ($status === 'TERKUNCI') {
                $milik = $slips->get($run->id) ?? collect();
                $baris['jumlah_orang'] = $milik->count();
                $baris['total_thp'] = (int) $milik->sum(fn (HrisPayrollSlip $s) => (int) ($s->isi['thp'] ?? 0));
                $total += $baris['total_thp'];
            }
            $bulan[] = $baris;
        }

        return ['tahun' => $tahun, 'bulan' => $bulan, 'total_thp' => $total];
    }

    /** @return array{baris:array<int,array<string,mixed>>, hari_raya:string} */
    private function masukanTampil(HrisPayrollRun $run): array
    {
        $m = is_array($run->masukan) ? $run->masukan : [];

        return ['baris' => array_values(is_array($m['baris'] ?? null) ? $m['baris'] : []),
            'hari_raya' => (string) ($m['hari_raya'] ?? '')];
    }

    // ------------------------------------------------------------------ susun

    /**
     * Draft (or re-draft) a month. HR only. Locked months refuse (409).
     * A changed fingerprint voids a stored approval + audits the fall.
     */
    public function susun(array $me, string $bulan, array $in): array
    {
        $this->lingkup->assertHr($me, 'Menyusun draf payroll');
        $bulan = self::bulanValid($bulan);
        $atur = $this->pengaturan->pengaturan();
        // A key the caller left out keeps its stored value, so setting only
        // the feast date can never wipe the attendance HR typed earlier.
        $tersimpan = HrisPayrollRun::query()->where('bulan', $bulan)->first()?->masukan;
        $tersimpan = is_array($tersimpan) ? $tersimpan : [];
        $masukan = $this->bersihMasukan($in + [
            'baris' => array_values(is_array($tersimpan['baris'] ?? null) ? $tersimpan['baris'] : []),
            'hari_raya' => $tersimpan['hari_raya'] ?? '',
        ]);
        $draf = $this->hitungDraf($bulan, $masukan, $atur);

        $run = HrisPayrollRun::query()->getConnection()->transaction(function () use ($bulan, $masukan, $draf, $me) {
            HrisPayrollRun::query()->firstOrCreate(['bulan' => $bulan], ['status' => 'DRAF']);
            $row = HrisPayrollRun::query()->where('bulan', $bulan)->lockForUpdate()->firstOrFail();
            if (strtoupper((string) $row->status) === 'TERKUNCI') {
                throw new HrisError('run_terkunci',
                    "Run {$bulan} sudah dikunci. Selisih ikut bulan berikut via rapel.", 409,
                    ['bulan' => $bulan]);
            }
            $sidikLama = (string) $row->sidik_draf;
            $row->fill(['masukan' => $masukan, 'sidik_draf' => $draf['sidik'],
                'disusun_oleh_id' => mb_substr(Teks::s($me['id'] ?? ''), 0, 64),
                'catatan_finance' => '']);
            if ($sidikLama !== '' && $sidikLama !== $draf['sidik'] && self::adaPersetujuan($row)) {
                $row->fill(self::kosongkanPersetujuan() + ['status' => 'DRAF']);
                $row->save();
                $this->audit->record(Teks::s($me['name'] ?? ''), 'persetujuan_gugur',
                    'hris_payroll_run', $bulan, ['sidik_lama' => $sidikLama, 'sidik_baru' => $draf['sidik']]);
            } else {
                $row->save();
            }
            $this->audit->record(Teks::s($me['name'] ?? ''), 'draf_disusun',
                'hris_payroll_run', $bulan, ['sidik' => $draf['sidik'], 'baris' => count($draf['baris'])]);

            return $row->fresh();
        });

        return $this->bentukDraf($run, $draf, $me);
    }

    // ------------------------------------------------------------------ setuju

    /**
     * Approve the current draft in ONE peran (hr | finance | owner). The
     * approval binds `sidik` (what the client saw) to the stored sidik_draf;
     * a mismatch is 409 sidik_berubah. A person holding several roles calls
     * once per peran. Approving a peran twice is a no-op. The drafter may
     * approve as hr but never as finance/owner. The third approval locks the
     * run in the same transaction; a failing lock precondition rolls the
     * approval back and surfaces the lock's own error.
     */
    public function setuju(array $me, string $bulan, array $in): array
    {
        $peran = Teks::s($in['peran'] ?? '');
        if (! in_array($peran, self::PERAN, true)) {
            throw new HrisError('validation_failed', 'Peran persetujuan harus hr, finance, atau owner.', 422);
        }
        match ($peran) {
            'hr' => $this->lingkup->assertHr($me, 'Menyetujui draf payroll sebagai HR'),
            'finance' => $this->assertFinanceSiap($me),
            'owner' => $this->lingkup->assertPemilik($me, 'Menyetujui draf payroll sebagai pemilik'),
        };
        $bulan = self::bulanValid($bulan);
        $sidik = Teks::s($in['sidik'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        $saya = Teks::s($me['id'] ?? '');
        $atur = $this->pengaturan->pengaturan();

        $hasil = HrisPayrollRun::query()->getConnection()->transaction(function () use ($bulan, $peran, $sidik, $nama, $saya, $atur) {
            $row = HrisPayrollRun::query()->where('bulan', $bulan)->lockForUpdate()->first();
            if (! $row) {
                throw new HrisError('not_found', "Draf payroll bulan {$bulan} belum disusun.", 404,
                    ['bulan' => $bulan]);
            }
            if (strtoupper((string) $row->status) === 'TERKUNCI') {
                throw new HrisError('run_terkunci', "Run {$bulan} sudah dikunci.", 409, ['bulan' => $bulan]);
            }
            if ($peran !== 'hr' && $saya !== '' && (string) $row->disusun_oleh_id === $saya) {
                throw new HrisError('penyusun_tidak_boleh_setuju',
                    'Penyusun draf tidak boleh menyetujui drafnya sendiri.', 403, ['bulan' => $bulan]);
            }
            if ($sidik === '' || $sidik !== (string) $row->sidik_draf) {
                throw new HrisError('sidik_berubah', 'Draf sudah berubah. Muat ulang lalu tinjau lagi.', 409,
                    ['bulan' => $bulan]);
            }
            if (self::sudahSetuju($row, $peran)) {
                return [$row->fresh(), null];
            }
            $nama120 = mb_substr($nama, 0, 120);
            $now = Carbon::now();
            $row->fill(match ($peran) {
                'hr' => ['setuju_hr_oleh' => $nama120, 'setuju_hr_at' => $now],
                'finance' => ['setuju_finance' => true, 'disetujui_finance_oleh' => $nama120,
                    'setuju_finance_at' => $now, 'catatan_finance' => ''],
                'owner' => ['setuju_owner_oleh' => $nama120, 'setuju_owner_at' => $now],
            })->fill(['status' => 'REVIEW'])->save();
            $this->audit->record($nama, 'draf_disetujui', 'hris_payroll_run', $bulan,
                ['sidik' => (string) $row->sidik_draf, 'peran' => $peran]);
            if (self::jumlahSetuju($row) < count(self::PERAN)) {
                return [$row->fresh(), null];
            }

            return $this->kunciDalam($row, $bulan, $nama, $atur);
        });

        return $hasil[1] !== null ? $this->bentukKunci($hasil[0], $hasil[1], $me) : $this->bentukRun($hasil[0], $me);
    }

    private function assertFinanceSiap(array $me): void
    {
        if ($this->lingkup->financeIds() === []) {
            throw new HrisError('finance_belum_ditunjuk',
                'Tunjuk Finance dulu di Pengaturan payroll.', 422);
        }
        $this->lingkup->assertFinance($me, 'Menyetujui draf payroll');
    }

    // -------------------------------------------------------------- kembalikan

    /**
     * Finance or the owner sends the draft back to HR with a required note.
     * Works on an unapproved or partly approved draft and VOIDS ALL approvals
     * (hr, finance, owner), so a mistaken approval can be withdrawn. `peran`
     * (finance | owner) is optional: it records which role returned the draft
     * and must be one the caller holds; omitted, finance wins over owner.
     * The note is stored in catatan_finance (the column name predates the
     * owner); a locked month refuses (409) — history is never reopened.
     */
    public function kembalikan(array $me, string $bulan, array $in): array
    {
        $this->lingkup->assertFinanceAtauPemilik($me, 'Mengembalikan draf payroll');
        $peran = Teks::s($in['peran'] ?? '');
        if ($peran !== '' && ! in_array($peran, ['finance', 'owner'], true)) {
            throw new HrisError('validation_failed', 'Peran pengembalian harus finance atau owner.', 422);
        }
        if ($peran === 'finance') {
            $this->lingkup->assertFinance($me, 'Mengembalikan draf payroll sebagai Finance');
        } elseif ($peran === 'owner') {
            $this->lingkup->assertPemilik($me, 'Mengembalikan draf payroll sebagai pemilik');
        } else {
            $peran = $this->lingkup->isFinance($me) ? 'finance' : 'owner';
        }
        $bulan = self::bulanValid($bulan);
        $catatan = mb_substr(Teks::s($in['catatan'] ?? ''), 0, 255);
        if ($catatan === '') {
            throw new HrisError('validation_failed', 'Catatan pengembalian wajib diisi.', 422);
        }
        $nama = Teks::s($me['name'] ?? '');

        $run = HrisPayrollRun::query()->getConnection()->transaction(function () use ($bulan, $nama, $catatan, $peran) {
            $row = HrisPayrollRun::query()->where('bulan', $bulan)->lockForUpdate()->first();
            if (! $row) {
                throw new HrisError('not_found', "Draf payroll bulan {$bulan} belum disusun.", 404,
                    ['bulan' => $bulan]);
            }
            if (strtoupper((string) $row->status) === 'TERKUNCI') {
                throw new HrisError('run_terkunci', "Run {$bulan} sudah dikunci.", 409, ['bulan' => $bulan]);
            }
            $row->fill(self::kosongkanPersetujuan() + ['status' => 'DRAF', 'catatan_finance' => $catatan])->save();
            $this->audit->record($nama, 'draf_dikembalikan', 'hris_payroll_run', $bulan,
                ['catatan' => $catatan, 'peran' => $peran]);

            return $row->fresh();
        });

        return $this->bentukRun($run, $me);
    }

    // ------------------------------------------------------------------- kunci

    /**
     * Freeze the month; runs inside the third approval's transaction with the
     * run row already locked. Refused without all three approvals (422) or
     * while the overtime/claim queue is non-empty (422). The run flips to
     * TERKUNCI and every draft line becomes an immutable snapshot; kunci_oleh
     * is whoever gave the final approval. Any throw rolls the approval back.
     *
     * @return array{0:HrisPayrollRun,1:array}
     */
    private function kunciDalam(HrisPayrollRun $row, string $bulan, string $nama, array $atur): array
    {
        if (strtoupper((string) $row->status) === 'TERKUNCI') {
            throw new HrisError('sudah_terkunci', "Run {$bulan} sudah dikunci.", 409, ['bulan' => $bulan]);
        }
        if (self::jumlahSetuju($row) < count(self::PERAN)) {
            throw new HrisError('belum_disetujui',
                "Draf {$bulan} belum disetujui. Setujui dulu sebelum mengunci.", 422,
                ['bulan' => $bulan]);
        }
        $antrean = $this->hitungAntrean($bulan);
        if ($antrean > 0) {
            throw new HrisError('antrean_belum_kosong',
                "Masih ada {$antrean} lembur/klaim menunggu di bulan {$bulan}. Putuskan dulu sebelum mengunci.", 422,
                ['bulan' => $bulan, 'antrean' => $antrean]);
        }
        // Recompute from the STORED inputs so the frozen snapshot is
        // exactly what was approved; a sidik drift refuses instead of
        // freezing the wrong numbers.
        $masukan = is_array($row->masukan) ? $row->masukan : [];
        $draf = $this->hitungDraf($bulan, $masukan, $atur);
        $sisa = $this->prasyarat($bulan, $draf);
        if ($sisa !== []) {
            throw new HrisError('prasyarat_kunci',
                'Run belum bisa dikunci: '.implode(' ', array_column($sisa, 'pesan')), 422,
                ['bulan' => $bulan, 'prasyarat' => $sisa]);
        }
        if ($draf['sidik'] !== (string) $row->sidik_draf) {
            throw new HrisError('sidik_berubah',
                "Input {$bulan} berubah setelah persetujuan. Susun ulang lalu setujui lagi.", 422,
                ['bulan' => $bulan]);
        }
        foreach ($draf['baris'] as $b) {
            HrisPayrollSlip::query()->updateOrCreate(
                ['run_id' => $row->id, 'user_id' => $b['user_id']],
                ['isi' => $this->potret($bulan, $b, $atur)]);
            // Paid-out leave leaves the ledger with the lock; too small a
            // balance refuses the whole lock.
            // The ledger is idempotent per source id, so sum the person's items
            // and deduct once.
            $hari = 0;
            foreach ($b['tambahan'] as $item) {
                $hari += max(0, (int) ($item['kompensasi_cuti_hari'] ?? 0));
            }
            if ($hari > 0) {
                $this->saldo->gunakan($b['user_id'], 'CUTI', $hari, 'KOMPENSASI_PAYROLL',
                    "{$bulan}:{$b['user_id']}", "Kompensasi sisa cuti, run {$bulan}");
            }
        }
        $row->fill(['status' => 'TERKUNCI', 'kunci_oleh' => mb_substr($nama, 0, 120)])->save();
        // One lock: a locked run also closes the month's attendance, so nothing
        // can change under the snapshot. HR may have locked the period first.
        if (! $this->makan->terkunci($bulan)) {
            $this->makan->kunci($bulan, $nama);
        }
        $this->audit->record($nama, 'run_dikunci', 'hris_payroll_run', $bulan,
            ['sidik' => (string) $row->sidik_draf, 'baris' => count($draf['baris'])]);

        return [$row->fresh(), $draf];
    }

    // --------------------------------------------------------- approval state

    private static function sudahSetuju(HrisPayrollRun $run, string $peran): bool
    {
        return match ($peran) {
            'hr' => $run->setuju_hr_at !== null,
            'finance' => (bool) $run->setuju_finance,
            'owner' => $run->setuju_owner_at !== null,
            default => false,
        };
    }

    public static function jumlahSetuju(HrisPayrollRun $run): int
    {
        return count(array_filter(self::PERAN, fn (string $p) => self::sudahSetuju($run, $p)));
    }

    private static function adaPersetujuan(HrisPayrollRun $run): bool
    {
        return self::jumlahSetuju($run) > 0;
    }

    /** @return array<string,mixed> column values that clear all three approvals */
    private static function kosongkanPersetujuan(): array
    {
        return ['setuju_finance' => false, 'disetujui_finance_oleh' => '', 'setuju_finance_at' => null,
            'setuju_hr_oleh' => null, 'setuju_hr_at' => null,
            'setuju_owner_oleh' => null, 'setuju_owner_at' => null];
    }

    // ------------------------------------------------------------------- rapel

    /**
     * Record a signed correction for month N, paid out in month N+1. HR only.
     * A locked target month refuses (409): history is never edited.
     */
    public function rapel(array $me, string $bulan, array $in): array
    {
        $this->lingkup->assertHr($me, 'Mencatat rapel payroll');
        $bulan = self::bulanValid($bulan);
        $uid = Teks::s($in['user_id'] ?? '');
        if ($uid === '' || strlen($uid) > 64) {
            throw new HrisError('validation_failed', 'User id rapel tidak valid.', 422);
        }
        $selisih = $in['selisih'] ?? null;
        if (! is_numeric($selisih) || (int) $selisih == 0) {
            throw new HrisError('validation_failed', 'Selisih rapel harus rupiah bukan nol.', 422);
        }
        $target = Carbon::parse($bulan.'-01', 'Asia/Jakarta')->addMonthNoOverflow()->format('Y-m');
        $kunci = HrisPayrollRun::query()->where('bulan', $target)->first();
        if ($kunci && strtoupper((string) $kunci->status) === 'TERKUNCI') {
            throw new HrisError('run_terkunci',
                "Run {$target} sudah dikunci. Rapel tidak bisa masuk bulan terkunci.", 409,
                ['bulan' => $target]);
        }
        $row = HrisPayrollRapel::query()->create([
            'bulan' => $target, 'user_id' => $uid,
            'selisih' => (int) $selisih,
            'alasan' => mb_substr(Teks::s($in['alasan'] ?? ''), 0, 255),
        ]);
        $this->audit->record(Teks::s($me['name'] ?? ''), 'rapel_dicatat',
            'hris_payroll_run', $bulan, ['bulan_target' => $target, 'user_id' => $uid]);

        return ['bulan_sumber' => $bulan, 'bulan_target' => $target,
            'user_id' => $uid, 'selisih' => (int) $row->selisih, 'id' => $row->id];
    }

    // ------------------------------------------------------------ bank/export

    /**
     * Transfer file from the frozen snapshot. Locked months only: there is
     * deliberately no live preview — the file the bank executes must be the
     * numbers the owner froze. Rows come out in deterministic user_id order
     * (see slipTerkunci); split them per bank_nama downstream.
     */
    public function bankCsv(array $me, string $bulan): string
    {
        $this->lingkup->assertHrAtauFinance($me, 'Mengunduh berkas bank payroll');
        $slips = $this->slipTerkunci(self::bulanValid($bulan));
        $baris = ['bulan,user_id,nama,bank_nama,bank_no,pokok,tunjangan_jabatan,transport_makan,tunjangan_kehadiran,lembur,thr,rapel,tunjangan_pajak,klaim,tambahan,potongan_lain,denda,bpjs_karyawan,thp'];
        foreach ($slips as $s) {
            $i = $s->isi;
            $baris[] = implode(',', [
                $s->bulan ?? $bulan, self::csv($i['user_id'] ?? ''), self::csv($i['nama'] ?? ''),
                self::csv($i['bank_nama'] ?? ''), self::csv($i['bank_no'] ?? ''),
                (int) ($i['pokok'] ?? 0), (int) ($i['tunjangan_jabatan'] ?? 0),
                (int) ($i['transport_makan'] ?? 0), (int) ($i['tunjangan_kehadiran'] ?? 0),
                (int) ($i['lembur'] ?? 0), (int) ($i['thr'] ?? 0), (int) ($i['rapel'] ?? 0),
                (int) ($i['tunjangan_pajak'] ?? 0), (int) ($i['klaim'] ?? 0),
                (int) ($i['total_tambahan'] ?? 0), (int) ($i['total_potongan_lain'] ?? 0),
                (int) ($i['denda_telat'] ?? 0) + (int) ($i['denda_alpa'] ?? 0),
                (int) ($i['bpjs_karyawan']['total'] ?? 0),
                (int) ($i['thp'] ?? 0),
            ]);
        }

        return implode("\n", $baris)."\n";
    }

    /** Snapshot workbook (minimal stored-zip XLSX, no extra dependency). */
    public function exportXlsx(array $me, string $bulan): string
    {
        $this->lingkup->assertHrAtauFinance($me, 'Mengekspor snapshot payroll');
        $slips = $this->slipTerkunci(self::bulanValid($bulan));
        $kepala = ['bulan', 'user_id', 'nama', 'bank_nama', 'bank_no', 'pokok',
            'tunjangan_jabatan', 'transport_makan', 'tunjangan_kehadiran', 'lembur',
            'thr', 'rapel', 'tunjangan_pajak', 'klaim', 'tambahan', 'potongan_lain', 'denda', 'bpjs_karyawan', 'thp'];

        $komponenMuncul = [];
        foreach ($slips as $s) {
            $i = $s->isi;
            if (isset($i['komponen']) && is_array($i['komponen'])) {
                foreach ($i['komponen'] as $k) {
                    $nama = trim((string) ($k['nama'] ?? ''));
                    $kode = trim((string) ($k['kode'] ?? $nama));
                    if ($kode !== '' && ! isset($komponenMuncul[$kode])) {
                        $komponenMuncul[$kode] = $nama !== '' ? $nama : $kode;
                    }
                }
            }
        }

        foreach ($komponenMuncul as $namaKomponen) {
            $kepala[] = $namaKomponen;
        }

        $rows = [$kepala];
        foreach ($slips as $s) {
            $i = $s->isi;
            $row = [$s->bulan ?? $bulan, (string) ($i['user_id'] ?? ''), (string) ($i['nama'] ?? ''),
                (string) ($i['bank_nama'] ?? ''), (string) ($i['bank_no'] ?? ''),
                (int) ($i['pokok'] ?? 0), (int) ($i['tunjangan_jabatan'] ?? 0),
                (int) ($i['transport_makan'] ?? 0), (int) ($i['tunjangan_kehadiran'] ?? 0),
                (int) ($i['lembur'] ?? 0), (int) ($i['thr'] ?? 0), (int) ($i['rapel'] ?? 0),
                (int) ($i['tunjangan_pajak'] ?? 0), (int) ($i['klaim'] ?? 0),
                (int) ($i['total_tambahan'] ?? 0), (int) ($i['total_potongan_lain'] ?? 0),
                (int) ($i['denda_telat'] ?? 0) + (int) ($i['denda_alpa'] ?? 0),
                (int) ($i['bpjs_karyawan']['total'] ?? 0),
                (int) ($i['thp'] ?? 0)];

            if ($komponenMuncul !== []) {
                $petaNilai = [];
                if (isset($i['komponen']) && is_array($i['komponen'])) {
                    foreach ($i['komponen'] as $k) {
                        $kode = trim((string) ($k['kode'] ?? $k['nama'] ?? ''));
                        $petaNilai[$kode] = (int) ($k['nilai'] ?? 0);
                    }
                }
                foreach (array_keys($komponenMuncul) as $kode) {
                    $row[] = (int) ($petaNilai[$kode] ?? 0);
                }
            }
            $rows[] = $row;
        }

        return self::xlsxMinimal($rows);
    }

    // ------------------------------------------------------------- computation

    /**
     * The single draft computation: susun and kunci share it, so the frozen
     * snapshot is always exactly what the draft previewed.
     *
     * @return array{sidik:string, baris:array<int,array<string,mixed>>, total_thp:int}
     */
    private function hitungDraf(string $bulan, array $masukan, array $atur): array
    {
        $tahun = (int) substr($bulan, 0, 4);
        $hariRaya = $masukan['hari_raya'] ?? '';
        $thrAktif = self::thrAktif($bulan, $hariRaya, (int) ($atur['thrHMinus'] ?? 0));
        $perBaris = $masukan['baris'] ?? [];

        $uids = HrisGajiStruktur::query()->pluck('user_id')->all();
        foreach ($perBaris as $b) {
            $uids[] = $b['user_id'];
        }
        $uids = array_values(array_unique(array_filter(array_map(
            fn ($u) => is_array($u) || is_object($u) ? '' : trim((string) $u), $uids))));

        $karyawan = HrisKaryawan::query()->with(['jabatan', 'divisi'])->get()->keyBy(fn (HrisKaryawan $k) => (string) $k->user_id);
        $awalBulan = $bulan.'-01';
        $akhirBulan = HrisPayrollHitung::rentangBulan($bulan)[1];
        $luarMasa = function (?HrisKaryawan $k) use ($awalBulan, $akhirBulan): bool {
            $keluar = $k?->tanggal_keluar?->format('Y-m-d');
            $gabung = $k?->tanggal_gabung?->format('Y-m-d');

            return ($keluar !== null && $keluar < $awalBulan) || ($gabung !== null && $gabung > $akhirBulan);
        };

        $nama = $this->namaSemua(array_values(array_unique([...$uids, ...$karyawan->keys()->all()])));
        [$strukturPeta, $pergantianPeta] = $this->pengaturan->paketBulan($uids, $bulan);
        [$kehadiran, $harian] = $this->rekap->ringkasanGajiLengkap($bulan);
        $lulusPeta = $this->tanggalLulusPeta($uids, $bulan, $karyawan);
        $baris = [];
        $pergantianTertahan = [];
        // Per person: bank account, PTKP and allowance tax flags that do not
        // show in the amounts but still change what is paid or filed.
        $sidikStruktur = [];
        foreach ($uids as $uid) {
            $m = $perBaris[$uid] ?? [];
            $k = $karyawan->get($uid);
            $struktur = $strukturPeta[$uid] ?? $this->pengaturan->strukturUntukBulan($uid, $bulan);
            $lemburJam = $this->jamLemburDisetujui($uid, $bulan);
            $klaim = $this->klaimDisetujui($uid, $bulan);
            $rapel = $this->rapelBulan($uid, $bulan);
            if ($luarMasa($k)) {
                // Not employed this month: paid only what is still owed to them.
                if ($m === [] && $lemburJam <= 0 && $klaim === 0 && $rapel === 0) {
                    continue;
                }
                $absen = ['hadir' => 0.0, 'hari_kerja' => (float) ($atur['hariKerjaSebulan'] ?? self::HADIR_DEFAULT), 'hari_dibayar' => 0.0,
                    'telat_kali' => 0, 'alpa_hari' => 0, 'sumber' => 'keluar', 'rincian' => []];
            } else {
                $absen = self::kehadiranEfektif($m, $kehadiran[$uid] ?? null, (int) ($atur['hariKerjaSebulan'] ?? self::HADIR_DEFAULT));
            }
            // A package that changes mid-month is split by date; when the split
            // cannot be known without guessing, the month stays on the package
            // paid before the change (as under bulan_berikutnya) and HR is told.
            $pergantian = $luarMasa($k) ? null : ($pergantianPeta[$uid] ?? null);
            $bagi = null;
            $tertahan = null;
            if ($pergantian !== null) {
                $hasilBagi = self::bagiSegmen($m, $absen, $harian[$uid] ?? null, $pergantian['tanggal']);
                if (isset($hasilBagi['segmen'])) {
                    $bagi = $hasilBagi['segmen'];
                } elseif (isset($hasilBagi['tunggal'])) {
                    // Employed on one side of the date only: that side's package is the whole month.
                    $struktur = $hasilBagi['tunggal'] === 'lama' ? $pergantian['lama'] + $struktur : $struktur;
                } else {
                    $struktur = $pergantian['lama'] + $struktur;
                    $tertahan = ['tanggal' => $pergantian['tanggal'], 'alasan' => $hasilBagi['alasan'],
                        'pesan' => self::pesanTertahan($pergantian['tanggal'], $hasilBagi['alasan'])];
                    $pergantianTertahan[] = ['user_id' => $uid, 'nama' => $nama[$uid] ?? $uid] + $tertahan;
                }
            }
            $flagTunjangan = fn (array $st): array => array_map(
                fn ($t) => is_array($t) ? [(bool) ($t['kena_pajak'] ?? true), (bool) ($t['kena_bpjs'] ?? true)] : null,
                array_values(is_array($st['tunjangan'] ?? null) ? $st['tunjangan'] : []));
            $sidikStruktur[$uid] = [
                (string) ($struktur['bank_nama'] ?? ''), (string) ($struktur['bank_no'] ?? ''),
                (string) ($struktur['ptkp'] ?? 'TK/0'), $flagTunjangan($struktur),
                ...($bagi !== null ? [$flagTunjangan($pergantian['lama'] + $struktur)] : []),
            ];
            $makan = $this->makan->barisUntuk($uid, $bulan, $struktur, $bagi !== null ? $pergantian : null);
            // Karyawan is the record of employment; the structure's flag only
            // serves people without one.
            $probation = $k !== null ? strtoupper((string) $k->status_kerja) === 'PROBATION' : (bool) ($struktur['probation'] ?? false);
            // Graduating this month: probation is read from the dates, so only the
            // days before the graduation date can be fined, whenever the run is built.
            $lulus = $luarMasa($k) ? null : ($lulusPeta[$uid] ?? null);
            $dendaHitung = [];
            if ($lulus !== null) {
                $probation = true;
                if (($harian[$uid] ?? null) !== null) {
                    $sebelumLulus = Carbon::parse($lulus, 'Asia/Jakarta')->subDay()->format('Y-m-d');
                    $t = HrisRekapAbsensiService::ringkasTotal(HrisRekapAbsensiService::totalRentang(
                        $harian[$uid]['hari'], $harian[$uid]['izin_dibayar'], null, $sebelumLulus));
                    // A count HR typed for the line still wins, as everywhere else.
                    $dendaHitung = ['dendaTelatKali' => ($m['telat_kali'] ?? null) !== null ? (int) $m['telat_kali'] : (int) $t['telat_kali'],
                        'dendaAlpaHari' => ($m['alpa_hari'] ?? null) !== null ? (int) $m['alpa_hari'] : (int) $t['alpa_hari']];
                }
            }
            $hariManual = (array_key_exists('prorata_hari', $m) && $m['prorata_hari'] !== null)
                || (array_key_exists('hari_kerja', $m) && $m['hari_kerja'] !== null);
            $hadir = [
                'hadir' => $absen['hadir'],
                'hariKerja' => $absen['hari_kerja'],
                'lemburJam' => $lemburJam,
                'klaimDisetujui' => $klaim,
                'telatKali' => $absen['telat_kali'],
                'alpaHari' => $absen['alpa_hari'],
                'prorataHari' => $absen['hari_dibayar'],
                'uangMakan' => (int) $makan['total'],
                'statusKaryawan' => $probation ? 'probation' : 'tetap',
                'rapel' => $rapel,
                'tambahan' => self::totalItem($m['tambahan'] ?? []),
                'potonganLain' => self::totalItem($m['potongan_lain'] ?? []),
                'sumber' => $absen['sumber'],
                'rincian' => $absen['rincian'],
            ] + $dendaHitung + [
                'hari_manual' => $hariManual,
                'prorata_hari_manual' => $hariManual,
            ];
            if (isset($m['masa_kerja_bulan'])) {
                $masa = min(12, max(0, (int) $m['masa_kerja_bulan']));
            } elseif ($luarMasa($k) && $thrAktif) {
                $masa = $this->masaKerjaKeluar($k, $hariRaya);
            } else {
                $masa = $this->masaKerja($uid, $bulan);
            }
            $strukturHitung = $this->strukturEngine($struktur, $bulan, $tahun, $thrAktif ? $masa : null);
            if ($bagi !== null) {
                $strukturHitung['pergantian'] = ['tanggal' => $pergantian['tanggal'],
                    'lama' => $this->strukturEngine($pergantian['lama'] + $struktur, $bulan, $tahun, null)];
                foreach (['lama', 'baru'] as $segmen) {
                    $bagi[$segmen]['uangMakan'] = (int) $makan['segmen'][$segmen]['total'];
                }
                $hadir['segmen'] = $bagi;
            }
            $slip = HrisPayrollHitung::hitung($strukturHitung, $hadir, $atur);
            $manual = $m['thr_manual'] ?? null;
            if ($manual !== null) {
                $slip = $this->terapkanThrManual($slip, (int) $manual, $atur, $tahun,
                    HrisPayrollHitung::kategoriTerDariPtkp((string) ($struktur['ptkp'] ?? 'TK/0')));
            }
            $baris[] = [
                'user_id' => $uid, 'nama' => $nama[$uid] ?? $uid,
                'bank_nama' => (string) ($struktur['bank_nama'] ?? ''),
                'bank_no' => (string) ($struktur['bank_no'] ?? ''),
                'hadir' => $hadir['hadir'], 'hari_kerja' => $hadir['hariKerja'],
                'hari_dibayar' => $hadir['prorataHari'], 'telat_kali' => $hadir['telatKali'],
                'alpa_hari' => $hadir['alpaHari'], 'sumber_hadir' => $absen['sumber'],
                'rincian_hadir' => $absen['rincian'],
                'uang_makan' => $hadir['uangMakan'], 'hari_makan' => (int) $makan['hari_hadir'],
                'masa_kerja_bulan' => $masa,
                'pokok' => $slip['pokok'], 'tunjangan_jabatan' => $slip['tunjanganJabatan'],
                'transport_makan' => $slip['transportMakan'],
                'tunjangan_kehadiran' => $slip['tunjanganKehadiran'],
                'komponen' => $slip['komponen'],
                'lembur_jam' => $hadir['lemburJam'], 'lembur' => $slip['lembur'],
                'thr' => $slip['thr'], 'rapel' => $slip['rapel'],
                'tunjangan_pajak' => $slip['tunjanganPajak'], 'klaim' => $slip['klaim'],
                'bruto_pajak' => $slip['brutoPajak'], 'upah_bpjs' => $slip['upahBpjs'],
                'pph_ter' => $slip['pphTer'], 'bpjs_karyawan' => $slip['bpjsKaryawan'],
                'bpjs_perusahaan' => $slip['bpjsPerusahaan'],
                'denda_telat' => $slip['dendaTelat'], 'denda_alpa' => $slip['dendaAlpa'],
                'tambahan' => array_values($m['tambahan'] ?? []),
                'potongan_lain' => array_values($m['potongan_lain'] ?? []),
                'total_tambahan' => $slip['tambahan'], 'total_potongan_lain' => $slip['potonganLain'],
                'thp' => $slip['thp'],
                'jabatan' => $k?->jabatan?->nama,
                'divisi' => $k?->divisi?->nama,
            ] + ($bagi !== null ? ['pergantian_gaji' => ['tanggal' => $pergantian['tanggal']]] : [])
              + ($tertahan !== null ? ['pergantian_gaji_tertahan' => $tertahan] : []);
        }
        usort($baris, fn ($a, $b) => strcmp((string) $a['user_id'], (string) $b['user_id']));

        $orang = fn (string $uid): array => ['user_id' => $uid, 'nama' => $nama[$uid] ?? $uid];
        $tanpaStruktur = [];
        foreach ($karyawan as $uid => $k) {
            if (! in_array((string) $uid, $uids, true) && ! $luarMasa($k)) {
                $tanpaStruktur[] = $orang((string) $uid);
            }
        }

        $kanonik = ['bulan' => $bulan, 'versi_pengaturan' => (int) ($atur['versi'] ?? 0),
            'hari_raya' => $hariRaya,
            'pajak_aktif' => ($atur['pajakAktif'] ?? false) === true,
            'bpjs_aktif' => ($atur['bpjsAktif'] ?? false) === true,
            'baris' => array_map(fn ($b) => [
                $b['user_id'], $b['hadir'], $b['hari_kerja'], $b['masa_kerja_bulan'],
                $perBaris[$b['user_id']]['thr_manual'] ?? null,
                $perBaris[$b['user_id']]['prorata_hari'] ?? null,
                $b['lembur_jam'], $b['klaim'], $b['rapel'],
                $b['pokok'], $b['tunjangan_jabatan'] + $b['transport_makan'] + $b['tunjangan_kehadiran'],
                $b['denda_telat'], $b['denda_alpa'], $b['hari_dibayar'],
                $b['tambahan'], $b['potongan_lain'],
                $sidikStruktur[$b['user_id']] ?? null,
                // Only people whose package changes mid-month carry one more element,
                // so everyone else has no extra element.
                ...(isset($b['pergantian_gaji']) || isset($b['pergantian_gaji_tertahan']) ? [[
                    $b['pergantian_gaji']['tanggal'] ?? $b['pergantian_gaji_tertahan']['tanggal'],
                    isset($b['pergantian_gaji']),
                    array_map(fn (array $k) => [$k['kode'], $k['nilai']], $b['komponen']),
                ]] : []),
            ], $baris)];

        $total = 0;
        foreach ($baris as $b) {
            $total += (int) $b['thp'];
        }

        return ['sidik' => hash('sha256', json_encode($kanonik) ?: ''), 'baris' => $baris, 'total_thp' => $total,
            'peringatan' => ['tanpa_struktur' => $tanpaStruktur, 'pergantian_gaji' => $pergantianTertahan]];
    }

    /**
     * One person's attendance for the engine: what HR typed wins per field,
     * then the attendance recap, then the standard month when the person has
     * no scheduled day at all. Editing hadir moves paid days by the same amount,
     * so a correction never drops their paid leave.
     *
     * A joiner or leaver has fewer rostered days, so their own count would read
     * as a full month. They are paid against the standard working month instead:
     * 13 paid days of a 26-day month is half the salary.
     *
     * @param  array<string,mixed>  $m  stored per-line inputs
     * @param  array<string,int>|null  $auto  HrisRekapAbsensiService::ringkasTotal
     * @param  int  $standar  pengaturan hariKerjaSebulan
     * @return array{hadir:float,hari_kerja:float,hari_dibayar:float,telat_kali:int,alpa_hari:int,sumber:string,rincian:array<string,int>}
     */
    public static function kehadiranEfektif(array $m, ?array $auto, int $standar = self::HADIR_DEFAULT): array
    {
        $rincian = $auto ?? [];
        $bagian = (int) ($auto['hari_bulan'] ?? 0) > 0 && (int) ($auto['hari_aktif'] ?? 0) > 0
            ? min(1.0, (int) $auto['hari_aktif'] / (int) $auto['hari_bulan']) : 1.0;
        if ($auto !== null && (int) $auto['hari_kerja'] <= 0) {
            $auto = null;
        }
        // A partial month uses the person's own pattern stretched to the whole
        // month, so working every scheduled day pays exactly that fraction.
        $hariKerjaAuto = $auto === null ? $standar : ($bagian < 1.0 ? (int) $auto['hari_kerja'] / $bagian : (int) $auto['hari_kerja']);
        $hadir = (float) ($m['hadir'] ?? $auto['hadir'] ?? round($standar * $bagian));
        $hariKerja = (float) ($m['hari_kerja'] ?? $hariKerjaAuto);
        if (($m['prorata_hari'] ?? null) !== null) {
            $dibayar = (float) $m['prorata_hari'];
        } elseif ($auto !== null && ($m['hari_kerja'] ?? null) === null) {
            $dibayar = max(0.0, (float) $auto['hari_dibayar'] + $hadir - (float) $auto['hadir']);
        } else {
            $dibayar = $hadir;
        }
        $manual = false;
        foreach (['hadir', 'hari_kerja', 'prorata_hari', 'telat_kali', 'alpa_hari'] as $k) {
            $manual = $manual || ($m[$k] ?? null) !== null;
        }

        return ['hadir' => $hadir, 'hari_kerja' => $hariKerja, 'hari_dibayar' => min($dibayar, $hariKerja),
            'telat_kali' => (int) ($m['telat_kali'] ?? $auto['telat_kali'] ?? 0),
            'alpa_hari' => (int) ($m['alpa_hari'] ?? $auto['alpa_hari'] ?? 0),
            'sumber' => $manual ? 'manual' : ($auto !== null ? 'absensi' : 'bawaan'),
            'rincian' => $rincian];
    }

    /**
     * THE snapshot builder: the only place that maps a computed line to the
     * frozen row. kunci writes it, bank/export read it back untouched.
     */
    private function potret(string $bulan, array $b, array $atur): array
    {
        return [
            'bulan' => $bulan, 'user_id' => $b['user_id'], 'nama' => $b['nama'],
            'bank_nama' => $b['bank_nama'], 'bank_no' => $b['bank_no'],
            'pokok' => $b['pokok'], 'tunjangan_jabatan' => $b['tunjangan_jabatan'],
            'transport_makan' => $b['transport_makan'],
            'tunjangan_kehadiran' => $b['tunjangan_kehadiran'],
            'komponen' => $b['komponen'] ?? [],
            'lembur_jam' => $b['lembur_jam'], 'lembur' => $b['lembur'],
            'thr' => $b['thr'], 'rapel' => $b['rapel'],
            'tunjangan_pajak' => $b['tunjangan_pajak'], 'klaim' => $b['klaim'],
            'bruto_pajak' => $b['bruto_pajak'], 'upah_bpjs' => $b['upah_bpjs'],
            'pph_ter' => $b['pph_ter'], 'bpjs_karyawan' => $b['bpjs_karyawan'],
            'bpjs_perusahaan' => $b['bpjs_perusahaan'],
            'denda_telat' => $b['denda_telat'], 'denda_alpa' => $b['denda_alpa'],
            'thp' => $b['thp'],
            'hadir' => $b['hadir'], 'hari_kerja' => $b['hari_kerja'],
            'hari_dibayar' => $b['hari_dibayar'], 'telat_kali' => $b['telat_kali'],
            'alpa_hari' => $b['alpa_hari'], 'sumber_hadir' => $b['sumber_hadir'],
            'rincian_hadir' => $b['rincian_hadir'],
            'uang_makan' => $b['uang_makan'], 'hari_makan' => $b['hari_makan'],
            'masa_kerja_bulan' => $b['masa_kerja_bulan'],
            'versi_pengaturan' => (int) ($atur['versi'] ?? 0),
            'tambahan' => $b['tambahan'], 'potongan_lain' => $b['potongan_lain'],
            'total_tambahan' => $b['total_tambahan'], 'total_potongan_lain' => $b['total_potongan_lain'],
            'jabatan' => $b['jabatan'] ?? null,
            'divisi' => $b['divisi'] ?? null,
        ] + (isset($b['pergantian_gaji']) ? ['pergantian_gaji' => ['tanggal' => $b['pergantian_gaji']['tanggal']]] : []);
    }

    /**
     * Daily wage for leave compensation: basic salary + non-meal allowances, divided by working days.
     */
    private static function upahHarian(array $struktur, int $standar): int
    {
        $standar = max(1, $standar);
        $sebulan = self::gajiSebulanTanpaMakan($struktur);

        return (int) round($sebulan / $standar);
    }

    private static function gajiSebulanTanpaMakan(array $struktur): int
    {
        $sebulan = (int) ($struktur['pokok'] ?? 0);
        foreach ($struktur['tunjangan'] ?? [] as $t) {
            // The meal allowance follows attendance, so it is not part of a day's wage.
            $isMakan = isset($t['kode']) && trim((string) $t['kode']) !== ''
                ? mb_strtolower(trim((string) $t['kode'])) === 'makan'
                : self::emberUntuk((string) ($t['nama'] ?? '')) === 'tunjanganMakan';
            if (! $isMakan) {
                $sebulan += max(0, (int) ($t['nominal'] ?? 0));
            }
        }

        return $sebulan;
    }

    /**
     * People whose last day falls in this month, with what their unused leave
     * would pay. Only a suggestion: nothing is paid until HR adds it to the draft.
     *
     * @return array<int,array<string,mixed>>
     */
    private function keluarBulanIni(string $bulan, array $masukan): array
    {
        [$awal, $akhir] = HrisPayrollHitung::rentangBulan($bulan);
        $orang = HrisKaryawan::query()->whereBetween('tanggal_keluar', [$awal, $akhir])->orderBy('tanggal_keluar')->get();
        $nama = $this->namaSemua($orang->map(fn (HrisKaryawan $k) => (string) $k->user_id)->all());
        $uidsKeluar = $orang->map(fn (HrisKaryawan $k) => (string) $k->user_id)->all();
        $strukturPeta = $this->pengaturan->strukturUntukBulanBanyak($uidsKeluar, $bulan);
        $standar = max(1, (int) ($this->pengaturan->pengaturan()['hariKerjaSebulan'] ?? self::HADIR_DEFAULT));
        $out = [];
        foreach ($orang as $k) {
            $uid = (string) $k->user_id;
            $struktur = $strukturPeta[$uid] ?? $this->pengaturan->strukturUntukBulan($uid, $bulan);
            $sebulan = self::gajiSebulanTanpaMakan($struktur);
            $sisa = max(0, $this->saldo->saldo($uid, 'CUTI'));
            $sudah = false;
            foreach ($masukan['baris'][$uid]['tambahan'] ?? [] as $item) {
                $sudah = $sudah || (int) ($item['kompensasi_cuti_hari'] ?? 0) > 0;
            }
            $out[] = ['user_id' => $uid, 'nama' => $nama[$uid] ?? $uid,
                'tanggal_keluar' => $k->tanggal_keluar->format('Y-m-d'), 'alasan_keluar' => (string) $k->alasan_keluar,
                'sisa_cuti' => $sisa, 'upah_harian' => (int) round($sebulan / $standar),
                'usulan_kompensasi' => (int) round($sisa * $sebulan / $standar), 'kompensasi_ditambahkan' => $sudah];
        }

        return $out;
    }

    /**
     * Proposed leave cash-out for the January run: employees with remaining leave
     * from the previous year exceeding the carryover limit.
     *
     * @return array<int,array{user_id:string,nama:string,sisa_akhir_tahun:int,batas:int,hari_usulan:int,upah_harian:int,usulan:int,ditambahkan:bool}>
     */
    public function pencairanCuti(string $bulan, array $masukan): array
    {
        if (! (bool) $this->settings->get('cutiPencairanAktif', false)) {
            return [];
        }
        if (substr($bulan, 5, 2) !== '01') {
            return [];
        }
        $batas = $this->settings->get('cutiBatasTerbawa');
        if ($batas === null) {
            return [];
        }
        $batas = (int) $batas;

        $tahun = (int) substr($bulan, 0, 4);
        $akhirTahunSebelumnya = ($tahun - 1).'-12-31';
        [$awalBulan, $akhirBulan] = HrisPayrollHitung::rentangBulan($bulan);

        $calon = HrisSaldoMutasi::query()
            ->where('jenis', 'CUTI')
            ->where('tanggal', '<=', $akhirTahunSebelumnya)
            ->groupBy('user_id')
            ->selectRaw('user_id, CAST(SUM(delta) AS SIGNED) as sisa_akhir_tahun')
            ->havingRaw('SUM(delta) > ?', [$batas])
            ->orderBy('user_id')
            ->get();

        if ($calon->isEmpty()) {
            return [];
        }

        $uids = $calon->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        $karyawanMap = HrisKaryawan::query()->whereIn('user_id', $uids)->get()->keyBy(fn (HrisKaryawan $k) => (string) $k->user_id);
        $namaMap = $this->namaSemua($uids);
        $strukturPeta = $this->pengaturan->strukturUntukBulanBanyak($uids, $bulan);
        $standar = max(1, (int) ($this->pengaturan->pengaturan()['hariKerjaSebulan'] ?? self::HADIR_DEFAULT));

        $out = [];
        foreach ($calon as $c) {
            $uid = (string) $c->user_id;
            $k = $karyawanMap->get($uid);
            if (! $k) {
                continue;
            }
            if ($k->tanggal_keluar !== null) {
                $tglKeluar = $k->tanggal_keluar->format('Y-m-d');
                if ($tglKeluar <= $akhirBulan) {
                    continue;
                }
            }
            if ($k->tanggal_gabung !== null && $k->tanggal_gabung->format('Y-m-d') > $akhirBulan) {
                continue;
            }

            $sisaAkhirTahun = (int) $c->sisa_akhir_tahun;
            $saldoSekarang = max(0, $this->saldo->saldo($uid, 'CUTI'));
            $hariUsulan = min($saldoSekarang, $sisaAkhirTahun - $batas);
            if ($hariUsulan <= 0) {
                continue;
            }

            $struktur = $strukturPeta[$uid] ?? $this->pengaturan->strukturUntukBulan($uid, $bulan);
            $upahHarian = self::upahHarian($struktur, $standar);
            $usulan = (int) round($hariUsulan * $upahHarian);

            $sudah = false;
            foreach ($masukan['baris'][$uid]['tambahan'] ?? [] as $item) {
                $sudah = $sudah || (int) ($item['kompensasi_cuti_hari'] ?? 0) > 0;
            }

            $out[] = [
                'user_id' => $uid,
                'nama' => $namaMap[$uid] ?? $uid,
                'sisa_akhir_tahun' => $sisaAkhirTahun,
                'batas' => $batas,
                'hari_usulan' => $hariUsulan,
                'upah_harian' => $upahHarian,
                'usulan' => $usulan,
                'ditambahkan' => $sudah,
            ];
        }

        return $out;
    }

    /**
     * Split a month's paid days at the first day of the new package, from the
     * per-date attendance. A month HR corrected by hand (prorata_hari,
     * hari_kerja, or a hadir that moves the paid days) or without a per-date
     * recap cannot be split without guessing: the reason comes back instead.
     *
     * @param  array<string,mixed>  $m  stored per-line inputs
     * @param  array<string,mixed>  $absen  kehadiranEfektif() of the line
     * @param  array{hari:array<string,string>,izin_dibayar:array<string,bool>}|null  $harian
     * @return array{segmen?:array<string,array<string,float>>,tunggal?:string,alasan?:string}
     */
    private static function bagiSegmen(array $m, array $absen, ?array $harian, string $tanggal): array
    {
        if ($harian === null || $absen['rincian'] === [] || in_array($absen['sumber'], ['keluar', 'bawaan'], true)) {
            return ['alasan' => 'tanpa_rincian'];
        }
        // Not employed on any day of one side (joined after the date, or left
        // before it): the other package is the whole month, nothing to split.
        $adaSebelum = false;
        $adaSesudah = false;
        foreach ($harian['hari'] as $hari => $status) {
            if ($status === 'LUAR_MASA') {
                continue;
            }
            if ($hari < $tanggal) {
                $adaSebelum = true;
            } else {
                $adaSesudah = true;
            }
        }
        if (! $adaSesudah || ! $adaSebelum) {
            return ['tunggal' => $adaSesudah ? 'baru' : 'lama'];
        }
        if (($m['prorata_hari'] ?? null) !== null) {
            return ['alasan' => 'prorata_hari'];
        }
        if (($m['hari_kerja'] ?? null) !== null) {
            return ['alasan' => 'hari_kerja'];
        }
        $sebelum = Carbon::parse($tanggal, 'Asia/Jakarta')->subDay()->format('Y-m-d');
        $segmen = [];
        $jumlah = 0.0;
        foreach (['lama' => [null, $sebelum], 'baru' => [$tanggal, null]] as $nama => [$dari, $sampai]) {
            $t = HrisRekapAbsensiService::ringkasTotal(
                HrisRekapAbsensiService::totalRentang($harian['hari'], $harian['izin_dibayar'], $dari, $sampai));
            $segmen[$nama] = ['hariDibayar' => (float) $t['hari_dibayar'], 'cuti' => (float) $t['cuti'],
                'ph' => (float) $t['ph'], 'izinDibayar' => (float) $t['izin_dibayar']];
            $jumlah += (float) $t['hari_dibayar'];
        }
        if (abs($jumlah - (float) $absen['hari_dibayar']) > 0.000001) {
            return ['alasan' => ($m['hadir'] ?? null) !== null ? 'hadir' : 'rincian_tidak_cocok'];
        }

        return ['segmen' => $segmen];
    }

    /**
     * Graduation date of each person who leaves probation inside this month:
     * the start of the first non-cancelled PKWT/PKWTT contract that follows a
     * PROBATION one, else akhir_percobaan + 1 day while nothing follows the probation.
     * Read from dates, never from when the run is built.
     *
     * @param  array<int,string>  $uids
     * @param  Collection<string,HrisKaryawan>  $karyawan
     * @return array<string,string> user_id => Y-m-d
     */
    private function tanggalLulusPeta(array $uids, string $bulan, $karyawan): array
    {
        $awal = $bulan.'-01';
        $akhir = HrisPayrollHitung::rentangBulan($bulan)[1];
        $sehariSebelumAwal = Carbon::parse($awal, 'Asia/Jakarta')->subDay()->format('Y-m-d');
        $kontrak = HrisKontrak::query()->whereIn('user_id', $uids)->whereNull('dibatalkan_at')
            ->orderBy('mulai')->orderBy('created_at')->orderBy('id')->get()->groupBy('user_id');
        $peta = [];
        foreach ($uids as $uid) {
            $baris = $kontrak->get($uid) ?? collect();
            $sebelumnya = null;
            $ap = $karyawan->get($uid)?->akhir_percobaan?->format('Y-m-d');
            foreach ($baris as $r) {
                $mulai = $r->mulai->format('Y-m-d');
                // The first contract after a probation that only the profile recorded (no PROBATION row).
                // Only a probation that ended right before this month counts; an old one
                // must not mark a long-serving Karyawan as graduating now.
                $dariProfil = $sebelumnya === null && $ap !== null && $ap < $mulai && $ap >= $sehariSebelumAwal;
                if (($sebelumnya === 'PROBATION' || $dariProfil) && in_array($r->jenis, ['PKWT', 'PKWTT'], true) && $mulai >= $awal && $mulai <= $akhir) {
                    $peta[$uid] = $mulai;

                    continue 2;
                }
                $sebelumnya = $r->jenis;
            }
            // Nothing recorded after the probation yet: it still ends the day after akhir_percobaan,
            // so a run built before HR records the contract reads the same dates.
            if ($baris->isEmpty() || $sebelumnya === 'PROBATION') {
                if ($ap !== null) {
                    $lulus = Carbon::parse($ap, 'Asia/Jakarta')->addDay()->format('Y-m-d');
                    if ($lulus >= $awal && $lulus <= $akhir) {
                        $peta[$uid] = $lulus;
                    }
                }
            }
        }

        return $peta;
    }

    private static function pesanTertahan(string $tanggal, string $alasan): string
    {
        $mulai = HrisSlipService::labelTanggal($tanggal);
        $sebab = match ($alasan) {
            'prorata_hari' => 'baris ini punya isian prorata hari',
            'hari_kerja' => 'baris ini punya isian hari kerja',
            'hadir' => 'kehadiran baris ini dikoreksi dan mengubah hari dibayar',
            'tanpa_rincian' => 'rincian kehadiran per tanggal tidak tersedia',
            default => 'hari dibayar per tanggal tidak cocok dengan totalnya',
        };

        return "Gaji berubah mulai {$mulai}, tetapi {$sebab}. Pembagian per tanggal tidak diketahui, "
            .'jadi sebulan penuh dihitung dengan paket gaji lama. Selisihnya bisa dibayar lewat rapel bulan berikutnya.';
    }

    private static function totalItem(array $item): int
    {
        return array_sum(array_map(fn (array $i) => (int) $i['nominal'], $item));
    }

    // ----------------------------------------------------------------- helpers

    /** @return array{baris:array<string,array<string,mixed>>, hari_raya:string} */
    private function bersihMasukan(array $in): array
    {
        $hariRaya = PunchRules::tglValid($in['hari_raya'] ?? '');
        $baris = [];
        foreach (array_values(is_array($in['baris'] ?? null) ? $in['baris'] : []) as $b) {
            if (! is_array($b)) {
                throw new HrisError('validation_failed', 'Baris kehadiran harus objek.', 422);
            }
            $uid = Teks::s($b['user_id'] ?? '');
            if ($uid === '' || strlen($uid) > 64) {
                throw new HrisError('validation_failed', 'user_id baris kehadiran tidak valid.', 422);
            }
            $baris[$uid] = [
                'user_id' => $uid,
                'hadir' => self::desimal($b, 'hadir'),
                'hari_kerja' => self::desimal($b, 'hari_kerja'),
                'prorata_hari' => array_key_exists('prorata_hari', $b) && $b['prorata_hari'] !== null
                    ? self::desimal($b, 'prorata_hari') : null,
                'telat_kali' => ($b['telat_kali'] ?? null) === null ? null : self::bulat($b, 'telat_kali'),
                'alpa_hari' => ($b['alpa_hari'] ?? null) === null ? null : self::bulat($b, 'alpa_hari'),
                'masa_kerja_bulan' => array_key_exists('masa_kerja_bulan', $b) && $b['masa_kerja_bulan'] !== null
                    ? self::desimal($b, 'masa_kerja_bulan') : null,
                'thr_manual' => array_key_exists('thr_manual', $b) && $b['thr_manual'] !== null
                    ? self::rupiah($b['thr_manual']) : null,
                'tambahan' => self::bersihItem($b['tambahan'] ?? [], true),
                'potongan_lain' => self::bersihItem($b['potongan_lain'] ?? [], false),
            ];
        }

        return ['baris' => $baris, 'hari_raya' => $hariRaya];
    }

    /** @return array<int,array{nama:string,nominal:int,kompensasi_cuti_hari?:int}> */
    private static function bersihItem(mixed $v, bool $bolehCuti): array
    {
        $out = [];
        foreach (is_array($v) ? array_values($v) : [] as $i) {
            $nama = is_array($i) ? mb_substr(Teks::s($i['nama'] ?? ''), 0, 64) : '';
            $nominal = is_array($i) ? ($i['nominal'] ?? null) : null;
            if ($nama === '' || ! is_numeric($nominal) || (int) $nominal < 1) {
                throw new HrisError('validation_failed', 'Bonus atau potongan butuh nama dan nominal di atas nol.', 422);
            }
            $baris = ['nama' => $nama, 'nominal' => (int) $nominal];
            if ($bolehCuti && (int) ($i['kompensasi_cuti_hari'] ?? 0) > 0) {
                $baris['kompensasi_cuti_hari'] = (int) $i['kompensasi_cuti_hari'];
            }
            $out[] = $baris;
        }

        return $out;
    }

    private static function desimal(array $b, string $k): float|int|null
    {
        if (! array_key_exists($k, $b) || $b[$k] === null) {
            return null;
        }
        if (! is_numeric($b[$k]) || $b[$k] < 0) {
            throw new HrisError('validation_failed', "{$k} harus angka ≥ 0.", 422);
        }

        return $b[$k] + 0;
    }

    private static function bulat(array $b, string $k): int
    {
        $v = $b[$k] ?? 0;
        if (! is_numeric($v) || (int) $v != $v || $v < 0) {
            throw new HrisError('validation_failed', "{$k} harus bilangan bulat ≥ 0.", 422);
        }

        return (int) $v;
    }

    private static function rupiah(mixed $v): int
    {
        if (! is_numeric($v) || $v < 0) {
            throw new HrisError('validation_failed', 'thr_manual harus rupiah ≥ 0.', 422);
        }

        return (int) $v;
    }

    public static function bulanValid(mixed $v): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $v)) {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }

        return $v;
    }

    /**
     * THR is paid when the feast day falls inside the run month, or up to
     * thrHMinus days after the month ends (the H-7 March run for an early
     * April feast). Explicit window from pengaturan — no hard-coded month.
     */
    private static function thrAktif(string $bulan, string $hariRaya, int $hMinus): bool
    {
        if ($hariRaya === '') {
            return false;
        }
        if (substr($hariRaya, 0, 7) === $bulan) {
            return true;
        }
        $akhir = strtotime($bulan.'-01 +1 month -1 day');
        $raya = strtotime($hariRaya);
        if ($akhir === false || $raya === false) {
            return false;
        }
        $selisihHari = (int) floor(($raya - $akhir) / 86400);

        return $selisihHari >= 0 && $selisihHari <= max(0, $hMinus);
    }

    /** Months of service at the run month, capped at 12; unknown join = 12. */
    private function masaKerja(string $uid, string $bulan): int
    {
        try {
            $tgl = HrisKaryawan::query()->where('user_id', $uid)->first()?->tanggal_gabung;
            if ($tgl === null) {
                return 12;
            }
            $s = $tgl instanceof \DateTimeInterface ? $tgl->format('Y-m') : substr((string) $tgl, 0, 7);
            $beda = ((int) substr($bulan, 0, 4) * 12 + (int) substr($bulan, 5, 2))
                - ((int) substr($s, 0, 4) * 12 + (int) substr($s, 5, 2));

            return min(12, max(0, $beda));
        } catch (\Throwable) {
            return 12;
        }
    }

    /**
     * Whole months worked in the 12-month window before hari raya for an employee who has left (#420).
     * Uses the same calendar-month counting style as masaKerja ((Y2*12 + M2) - (Y1*12 + M1)),
     * ignoring the day of the month (effectively rounding to calendar month boundaries).
     * Months between max(tanggal_gabung, hari_raya - 12 months) and tanggal_keluar, clamped 0..12.
     */
    private function masaKerjaKeluar(?HrisKaryawan $k, string $hariRaya): int
    {
        if ($k === null || $k->tanggal_keluar === null || $hariRaya === '') {
            return 0;
        }

        try {
            $tglKeluar = $k->tanggal_keluar instanceof \DateTimeInterface
                ? $k->tanggal_keluar->format('Y-m')
                : substr((string) $k->tanggal_keluar, 0, 7);
            $mKeluar = ((int) substr($tglKeluar, 0, 4) * 12) + (int) substr($tglKeluar, 5, 2);

            $mHariRaya = ((int) substr($hariRaya, 0, 4) * 12) + (int) substr($hariRaya, 5, 2);
            $mJendelaAwal = $mHariRaya - 12;

            if ($k->tanggal_gabung !== null) {
                $tglGabung = $k->tanggal_gabung instanceof \DateTimeInterface
                    ? $k->tanggal_gabung->format('Y-m')
                    : substr((string) $k->tanggal_gabung, 0, 7);
                $mGabung = ((int) substr($tglGabung, 0, 4) * 12) + (int) substr($tglGabung, 5, 2);
                $mAwal = max($mGabung, $mJendelaAwal);
            } else {
                // Unknown join date: assume joined before the 12-month window (same as masaKerja defaulting to 12).
                $mAwal = $mJendelaAwal;
            }

            $beda = $mKeluar - $mAwal;

            return min(12, max(0, $beda));
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Named allowance rows → the four engine buckets. Unknown names ride the
     * jabatan bucket (display only — every bucket sums into the same gross).
     * Multiple rows in one bucket sum up; a taxable/liable row taints the
     * bucket (err toward compliance, documented).
     */
    private function strukturEngine(array $struktur, string $bulan, int $tahun, ?int $thrBulanKerja): array
    {
        $ember = [
            'tunjanganJabatan' => ['nilai' => 0, 'kenaPajak' => false, 'kenaBpjs' => false],
            'tunjanganTransport' => ['nilai' => 0, 'kenaPajak' => false, 'kenaBpjs' => false],
            'tunjanganMakan' => ['nilai' => 0, 'kenaPajak' => false, 'kenaBpjs' => false],
            'tunjanganKehadiran' => ['nilai' => 0, 'kenaPajak' => false, 'kenaBpjs' => false],
        ];
        $ada = false;
        foreach (is_array($struktur['tunjangan'] ?? null) ? $struktur['tunjangan'] : [] as $t) {
            if (! is_array($t)) {
                continue;
            }
            $ada = true;
            $punyaKode = isset($t['kode']) && trim((string) $t['kode']) !== '';
            if ($punyaKode) {
                $kode = mb_strtolower(trim((string) $t['kode']));
                if ($kode === 'makan') {
                    $ember['tunjanganMakan']['kenaPajak'] = $ember['tunjanganMakan']['kenaPajak'] || (bool) ($t['kena_pajak'] ?? true);
                    $ember['tunjanganMakan']['kenaBpjs'] = $ember['tunjanganMakan']['kenaBpjs'] || (bool) ($t['kena_bpjs'] ?? true);
                }

                continue;
            }
            $k = self::emberUntuk((string) ($t['nama'] ?? ''));
            $ember[$k]['nilai'] += max(0, (int) ($t['nominal'] ?? 0));
            $ember[$k]['kenaPajak'] = $ember[$k]['kenaPajak'] || (bool) ($t['kena_pajak'] ?? true);
            $ember[$k]['kenaBpjs'] = $ember[$k]['kenaBpjs'] || (bool) ($t['kena_bpjs'] ?? true);
        }
        // No allowance rows: buckets stay zero and untaxed (nothing to tax).
        if (! $ada) {
            foreach ($ember as $k => $v) {
                $ember[$k] = ['nilai' => 0, 'kenaPajak' => true, 'kenaBpjs' => true];
            }
        }

        return [
            'pokok' => (int) ($struktur['pokok'] ?? 0),
            'tunjangan' => is_array($struktur['tunjangan'] ?? null) ? array_values($struktur['tunjangan']) : [],
            'tunjanganJabatan' => $ember['tunjanganJabatan'],
            'tunjanganTransport' => $ember['tunjanganTransport'],
            // Pay comes from the attendance recap; this row only carries tax flags.
            'tunjanganMakan' => ['nilai' => 0] + $ember['tunjanganMakan'],
            'tunjanganKehadiran' => $ember['tunjanganKehadiran'],
            'kategoriTer' => HrisPayrollHitung::kategoriTerDariPtkp(
                (string) ($struktur['ptkp'] ?? 'TK/0')), 'bulan' => $bulan, 'tahun' => $tahun,
            'thrBulanKerja' => $thrBulanKerja,
            'ptkp' => (string) ($struktur['ptkp'] ?? 'TK/0'),
        ];
    }

    private static function emberUntuk(string $nama): string
    {
        $n = mb_strtolower($nama);
        if (str_contains($n, 'jabat')) {
            return 'tunjanganJabatan';
        }
        if (str_contains($n, 'makan') || str_contains($n, 'meal') || str_contains($n, 'konsumsi')) {
            return 'tunjanganMakan';
        }
        if (str_contains($n, 'hadir')) {
            return 'tunjanganKehadiran';
        }
        if (str_contains($n, 'transport') || str_contains($n, 'bbm')
            || str_contains($n, 'bensin') || str_contains($n, 'parkir') || str_contains($n, 'dinas')) {
            return 'tunjanganTransport';
        }

        return 'tunjanganJabatan';
    }

    /**
     * A manual THR override keeps the slip consistent: the gross moves by the
     * delta and the TER gross-up re-converges through the engine (the BPJS
     * wage never contains THR, so only tax + take-home move).
     */
    private function terapkanThrManual(array $slip, int $manual, array $atur, int $tahun, string $kategori = 'A'): array
    {
        $manual = max(0, $manual);
        $delta = $manual - (int) ($slip['thr'] ?? 0);
        if ($delta === 0) {
            return $slip;
        }
        $slip['thr'] = $manual;
        $slip['brutoPajak'] = (int) $slip['brutoPajak'] + $delta;
        $barisTer = [];
        try {
            if (($atur['pajakAktif'] ?? false) === true) {
                $barisTer = HrisPayrollTabel::tabelTer($atur, $tahun)['baris'] ?? [];
            }
        } catch (\Throwable) {
            $barisTer = [];
        }
        $tunjangan = 0;
        for ($i = 0; $i < 3; $i++) {
            $pph = HrisPayrollHitung::hitungPphTer($slip['brutoPajak'] + $tunjangan, $kategori, $barisTer);
            if ($pph === $tunjangan) {
                break;
            }
            $tunjangan = $pph;
        }
        $slip['tunjanganPajak'] = $tunjangan;
        $slip['pphTer'] = $tunjangan;
        $total = (int) $slip['pokok'] + (int) $slip['tunjanganJabatan'] + (int) $slip['transportMakan']
            + (int) $slip['tunjanganKehadiran'] + (int) $slip['lembur'] + $manual
            + (int) $slip['rapel'] + $tunjangan + (int) $slip['klaim'] + (int) $slip['tambahan']
            - (int) $slip['potonganLain']
            - (int) ($slip['bpjsKaryawan']['total'] ?? 0)
            - (int) ($slip['dendaTelat'] ?? 0) - (int) ($slip['dendaAlpa'] ?? 0);
        $slip['thp'] = HrisPayrollHitung::bulatkan($total, (string) ($atur['pembulatan'] ?? 'ratusan'));

        return $slip;
    }

    private function jamLemburDisetujui(string $uid, string $bulan): float
    {
        $jam = 0.0;
        foreach (HrisLembur::query()->where('user_id', $uid)->where('status', 'DISETUJUI')->get() as $r) {
            $tgl = (string) $r->tanggal->format('Y-m-d');
            if (HrisPayrollHitung::bulanRun($tgl) === $bulan) {
                $jam += (float) $r->jam;
            }
        }

        return $jam;
    }

    private function klaimDisetujui(string $uid, string $bulan): int
    {
        $nominal = 0;
        foreach (HrisKlaim::query()->where('user_id', $uid)->where('status', 'DISETUJUI')->get() as $r) {
            $tgl = (string) $r->tanggal->format('Y-m-d');
            if (HrisPayrollHitung::bulanRun($tgl) === $bulan) {
                $nominal += (int) $r->nominal;
            }
        }

        return $nominal;
    }

    /**
     * First month whose pay for a former employee is not locked yet, or null
     * when everything is settled: the month of the last working day, then any
     * later month that still owes them overtime, a claim, a correction or a
     * line HR typed. An open month reads the live salary structure
     * (hitungDraf), so the structure may only go once this returns null.
     */
    public function bulanGajiBelumTerkunci(string $uid, string $tanggalKeluar): ?string
    {
        $akhir = HrisPayrollHitung::bulanRun($tanggalKeluar);
        $bulan = [$akhir];
        foreach ([HrisLembur::class, HrisKlaim::class] as $model) {
            foreach ($model::query()->where('user_id', $uid)->where('status', 'DISETUJUI')->get(['tanggal']) as $r) {
                $bulan[] = HrisPayrollHitung::bulanRun((string) $r->tanggal->format('Y-m-d'));
            }
        }
        foreach (HrisPayrollRapel::query()->where('user_id', $uid)->pluck('bulan') as $b) {
            $bulan[] = (string) $b;
        }
        $terkunci = [];
        foreach (HrisPayrollRun::query()->where('bulan', '>=', $akhir)->get(['bulan', 'status', 'masukan']) as $run) {
            if (strtoupper((string) $run->status) === 'TERKUNCI') {
                $terkunci[] = (string) $run->bulan;
            } elseif (isset($run->masukan['baris'][$uid])) {
                $bulan[] = (string) $run->bulan;
            }
        }
        // Months before HRIS took over payroll were paid outside it and never get a run here.
        $mulai = max($akhir, HrisGajiTalentaService::BULAN_AWAL_SISTEM);
        $sisa = array_filter($bulan, fn (string $b) => $b >= $mulai && ! in_array($b, $terkunci, true));

        return $sisa === [] ? null : min($sisa);
    }

    private function rapelBulan(string $uid, string $bulan): int
    {
        return (int) (HrisPayrollRapel::query()->where('bulan', $bulan)->where('user_id', $uid)->sum('selisih') ?? 0);
    }

    /**
     * What still stands between this month and its lock, in the order HR works
     * through it. Empty means the owner may lock.
     *
     * @return array<int,array{kode:string,jumlah:int,pesan:string}>
     */
    private function prasyarat(string $bulan, array $draf): array
    {
        [$awal, $akhir] = HrisPayrollHitung::rentangBulan($bulan);
        $hitung = fn (string $model, array $status) => (int) $model::query()->whereIn('status', $status)
            ->whereBetween('tanggal_kerja', [$awal, $akhir])->count();
        $minus = count(array_filter($draf['baris'], fn (array $b) => (int) $b['thp'] < 0));
        $butir = [
            ['ketukan_menunggu', $this->makan->antreanDalamBulan($bulan), 'absen menunggu putusan.'],
            ['pengajuan_menunggu', (int) HrisPengajuan::query()->whereIn('status', [HrisPengajuan::MENUNGGU, HrisPengajuan::MENUNGGU_HRD])
                ->where('tgl_mulai', '<=', $akhir)->where('tgl_selesai', '>=', $awal)->count(), 'cuti/PH/izin menunggu putusan.'],
            ['koreksi_menunggu', (int) HrisKoreksiAbsen::query()->staf()->where('status', HrisKoreksiAbsen::MENUNGGU)
                ->whereBetween('tanggal_kerja', [$awal, $akhir])->count(), 'koreksi absen menunggu putusan.'],
            ['ubah_shift_menunggu', $hitung(HrisUbahShift::class, [HrisUbahShift::MENUNGGU, HrisUbahShift::APPLYING]), 'ubah shift menunggu putusan.'],
            ['lembur_klaim_menunggu', $this->hitungAntrean($bulan), 'lembur/klaim menunggu putusan.'],
            ['tanpa_struktur', count($draf['peringatan']['tanpa_struktur']), 'karyawan belum punya struktur gaji.'],
            ['thp_minus', $minus, 'kru dengan THP minus. Periksa potongannya.'],
        ];
        $sisa = [];
        if ($bulan >= Carbon::now('Asia/Jakarta')->format('Y-m')) {
            $sisa[] = ['kode' => 'bulan_belum_selesai', 'jumlah' => 1, 'pesan' => 'Bulan ini belum selesai.'];
        }
        foreach ($butir as [$kode, $jumlah, $pesan]) {
            if ($jumlah > 0) {
                $sisa[] = ['kode' => $kode, 'jumlah' => $jumlah, 'pesan' => "{$jumlah} {$pesan}"];
            }
        }

        return $sisa;
    }

    /** Waiting overtime + claims mapped to the month (the lock gate). */
    private function hitungAntrean(string $bulan): int
    {
        $n = 0;
        foreach (HrisLembur::query()
            ->whereIn('status', [HrisLemburService::MENUNGGU_KEPALA, HrisLemburService::MENUNGGU_HR])->get() as $r) {
            if (HrisPayrollHitung::bulanRun((string) $r->tanggal->format('Y-m-d')) === $bulan) {
                $n++;
            }
        }
        foreach (HrisKlaim::query()
            ->whereIn('status', [HrisKlaimService::MENUNGGU_KEPALA, HrisKlaimService::MENUNGGU_HR])->get() as $r) {
            if (HrisPayrollHitung::bulanRun((string) $r->tanggal->format('Y-m-d')) === $bulan) {
                $n++;
            }
        }

        return $n;
    }

    /** @return array<int,object> snapshot slips, oldest user first */
    private function slipTerkunci(string $bulan): array
    {
        $run = HrisPayrollRun::query()->where('bulan', $bulan)->first();
        if (! $run || strtoupper((string) $run->status) !== 'TERKUNCI') {
            throw new HrisError('run_belum_terkunci',
                "Run {$bulan} belum dikunci. Berkas bank dan export hanya dari snapshot terkunci.", 409,
                ['bulan' => $bulan]);
        }
        $slips = HrisPayrollSlip::query()->where('run_id', $run->id)->orderBy('user_id')->get()->all();
        foreach ($slips as $s) {
            $s->bulan = $bulan;
        }

        return $slips;
    }

    /**
     * Frozen snapshot of one user, or null when the month has no locked
     * slip for them. Reads the stored row only — never a live preview, and
     * never another user's row (the caller enforces the self gate).
     */
    public function slipBeku(string $bulan, string $uid): ?array
    {
        $bulan = self::bulanValid($bulan);
        $run = HrisPayrollRun::query()->where('bulan', $bulan)->first();
        if (! $run || strtoupper((string) $run->status) !== 'TERKUNCI') {
            return null;
        }
        $slip = HrisPayrollSlip::query()->where('run_id', $run->id)->where('user_id', $uid)->first();

        return is_array($slip?->isi) ? $slip->isi : null;
    }

    /**
     * Every frozen slip of a locked month, oldest user first.
     * Refuses unlocked months: reports read what the owner froze.
     *
     * @return array<int,array{user_id:string, isi:array<string,mixed>}>
     */
    public function daftarSlipBeku(string $bulan): array
    {
        $bulan = self::bulanValid($bulan);
        $run = HrisPayrollRun::query()->where('bulan', $bulan)->first();
        if (! $run) {
            throw new HrisError('not_found', "Run payroll bulan {$bulan} belum disusun.", 404,
                ['bulan' => $bulan]);
        }
        if (strtoupper((string) $run->status) !== 'TERKUNCI') {
            throw new HrisError('run_belum_terkunci',
                "Run {$bulan} belum dikunci. Laporan hanya dari snapshot terkunci.", 409,
                ['bulan' => $bulan]);
        }
        $out = [];
        foreach (HrisPayrollSlip::query()->where('run_id', $run->id)->orderBy('user_id')->get() as $s) {
            $out[] = ['user_id' => (string) $s->user_id, 'isi' => is_array($s->isi) ? $s->isi : []];
        }

        return $out;
    }

    /**
     * Employer-cost total of a frozen slip: take-home (which already
     * carries the signed rapel) plus the company BPJS share, plus a bonus
     * when the slip carries one. Reads the stored snapshot untouched — the
     * key owner stays potret(), this only sums what is there.
     */
    public static function totalLaporan(array $isi): int
    {
        $bpjs = $isi['bpjs_perusahaan'] ?? null;
        $perusahaan = is_array($bpjs) ? (int) ($bpjs['total'] ?? 0) : 0;

        return (int) ($isi['thp'] ?? 0) + $perusahaan + (int) ($isi['bonus'] ?? 0);
    }

    /** @return array<string,string> user_id → display name (best-effort) */
    private function namaSemua(array $uids): array
    {
        $out = [];
        try {
            foreach ($this->users->namesByIds($uids) as $id => $nama) {
                $nama = trim((string) $nama);
                $out[(string) $id] = $nama !== '' ? $nama : (string) $id;
            }
        } catch (\Throwable) {
            // Best-effort: unknown names fall back per row.
        }
        foreach ($uids as $u) {
            $out[$u] ??= $u;
        }

        return $out;
    }

    // ------------------------------------------------------------------ shapes

    /**
     * Run header. `persetujuan` lists the three approvals; `peran_saya` is
     * which peran the caller holds AND may still approve on this draft (empty
     * without a caller, once locked, or when nothing is left for them).
     */
    private function bentukRun(HrisPayrollRun $run, ?array $me = null): array
    {
        $oleh = fn (string $peran, ?string $nama, mixed $at) => self::sudahSetuju($run, $peran)
            ? ['oleh' => (string) $nama, 'at' => $at?->toIso8601String()] : null;

        return ['bulan' => (string) $run->bulan, 'status' => strtoupper((string) $run->status),
            'sidik_draf' => (string) $run->sidik_draf,
            'disetujui_finance' => (bool) $run->setuju_finance,
            'disetujui_finance_oleh' => (string) $run->disetujui_finance_oleh,
            'catatan_finance' => (string) ($run->catatan_finance ?? ''),
            'kunci_oleh' => (string) $run->kunci_oleh,
            'persetujuan' => [
                'hr' => $oleh('hr', $run->setuju_hr_oleh, $run->setuju_hr_at),
                'finance' => $oleh('finance', $run->disetujui_finance_oleh, $run->setuju_finance_at),
                'owner' => $oleh('owner', $run->setuju_owner_oleh, $run->setuju_owner_at),
            ],
            'peran_saya' => $me === null ? [] : $this->peranSaya($run, $me)];
    }

    /** @return array<int,string> */
    public function peranSaya(HrisPayrollRun $run, array $me): array
    {
        if (strtoupper((string) $run->status) === 'TERKUNCI') {
            return [];
        }
        $saya = Teks::s($me['id'] ?? '');
        $penyusun = $saya !== '' && (string) $run->disusun_oleh_id === $saya;
        $out = [];
        if (! self::sudahSetuju($run, 'hr') && $this->lingkup->isHr($me)) {
            $out[] = 'hr';
        }
        if (! $penyusun && ! self::sudahSetuju($run, 'finance') && $this->lingkup->isFinance($me)) {
            $out[] = 'finance';
        }
        if (! $penyusun && ! self::sudahSetuju($run, 'owner') && $this->lingkup->isPemilik($me)) {
            $out[] = 'owner';
        }

        return $out;
    }

    private function bentukDraf(HrisPayrollRun $run, array $draf, ?array $me = null): array
    {
        return $this->bentukRun($run, $me) + [
            'baris' => $draf['baris'], 'total_thp' => $draf['total_thp'],
            'jumlah_baris' => count($draf['baris']), 'hadir_otomatis' => true,
            'peringatan' => $draf['peringatan'], 'prasyarat' => $this->prasyarat((string) $run->bulan, $draf),
        ];
    }

    private function bentukKunci(HrisPayrollRun $run, array $draf, ?array $me = null): array
    {
        return $this->bentukRun($run, $me) + [
            'baris' => count($draf['baris']), 'total_thp' => $draf['total_thp'],
        ];
    }

    private static function csv(mixed $v): string
    {
        $s = is_array($v) || is_object($v) ? '' : (string) $v;
        if (str_contains($s, ',') || str_contains($s, '"') || str_contains($s, "\n")) {
            return '"'.str_replace('"', '""', $s).'"';
        }

        return $s;
    }

    // ------------------------------------------------------------- minimal xlsx

    /**
     * A dependency-free workbook: stored (uncompressed) ZIP entries need no
     * zlib, and inline strings need no shared-string table. Enough for the
     * frozen snapshot export; not a general spreadsheet writer.
     *
     * @param  array<int,array<int,string|int>>  $rows
     */
    private static function xlsxMinimal(array $rows): string
    {
        $huruf = function (int $i): string {
            $s = '';
            do {
                $s = chr(65 + ($i % 26)).$s;
                $i = intdiv($i, 26) - 1;
            } while ($i >= 0);

            return $s;
        };
        $sel = '';
        foreach ($rows as $r => $kolom) {
            $sel .= '<row r="'.($r + 1).'">';
            foreach (array_values($kolom) as $c => $v) {
                $ref = $huruf($c).($r + 1);
                if (is_int($v)) {
                    $sel .= '<c r="'.$ref.'"><v>'.$v.'</v></c>';
                } else {
                    $sel .= '<c r="'.$ref.'" t="inlineStr"><is><t>'
                        .htmlspecialchars((string) $v, ENT_XML1 | ENT_COMPAT, 'UTF-8')
                        .'</t></is></c>';
                }
            }
            $sel .= '</row>';
        }
        $berkas = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="snapshot" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'</Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetData>'.$sel.'</sheetData></worksheet>',
        ];

        $tubuh = '';
        $pusat = '';
        $geser = 0;
        foreach ($berkas as $nama => $isi) {
            $crc = crc32($isi) & 0xFFFFFFFF;
            $len = strlen($isi);
            $tubuh .= pack('VvvvvvVVVvv', 0x04034B50, 10, 0, 0, 0, 0, $crc, $len, $len, strlen($nama), 0)
                .$nama.$isi;
            $pusat .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 63, 10, 0, 0, 0, 0, $crc, $len, $len,
                strlen($nama), 0, 0, 0, 0, 0, $geser).$nama;
            $geser += 30 + strlen($nama) + $len;
        }
        $akhir = pack('VvvvvVVv', 0x06054B50, 0, 0, count($berkas), count($berkas),
            strlen($pusat), $geser, 0);

        return $tubuh.$pusat.$akhir;
    }
}
