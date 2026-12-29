<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisRosterEventService;
use App\Modules\Hris\Services\HrisRosterKelengkapanService;
use App\Modules\Hris\Services\HrisRosterService;
use App\Modules\Hris\Services\HrisUbahShiftService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/roster and /hris/me/jadwal (J6–J7, ADR-0012). HR plans every
 * shift Divisi; a Kepala Divisi plans the Divisi they head; every crew
 * member reads their own schedule.
 */
final class HrisRosterController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisRosterService $roster,
        private readonly HrisRosterKelengkapanService $kelengkapan,
        private readonly HrisRosterEventService $riwayat,
        private readonly HrisUbahShiftService $ubah,
    ) {
        parent::__construct($access);
    }

    public function ringkasan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['required', 'string', 'size:7'], 'divisi' => ['nullable', 'string', 'max:32']] + HrisHalaman::ATURAN);
        $ringkas = function () use ($me, $d) {
            $allowed = $this->lingkup->isHr($me) ? null : $this->lingkup->headDivisi($me);
            if ($allowed === []) {
                throw new HrisError('forbidden', 'Ringkasan roster hanya untuk HR dan Kepala Divisi.', 403);
            }
            $hasil = $this->kelengkapan->ringkasan($d['bulan'], $allowed);
            if (($d['divisi'] ?? '') !== '') {
                $hasil['divisi'] = array_values(array_filter($hasil['divisi'], fn ($x) => $x['kode'] === $d['divisi']));
            }

            return $hasil;
        };
        if (! HrisHalaman::diminta($d)) {
            return $this->run($ringkas);
        }

        try {
            $hasil = $ringkas();
            $belum = count(array_filter($hasil['divisi'], fn ($x) => ! $x['selesai'] && $x['sel_wajib'] > 0));
            $hal = HrisHalaman::potong($hasil['divisi'], $d);

            return ApiResponse::ok(array_merge($hasil, ['divisi' => $hal['data']]), $hal['meta'] + ['belum' => $belum]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function selesai(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['required', 'string', 'size:7'], 'divisi_id' => ['required', 'string', 'max:26'],
            'selesai' => ['required', 'boolean'], 'berubah' => ['sometimes', 'integer', 'min:1']]);

        return $this->run(function () use ($me, $d) {
            if (! $this->lingkup->isHr($me)) {
                $allowed = $this->lingkup->headDivisi($me);
                $division = HrisDivisi::query()->find($d['divisi_id']);
                if (! $division || ! in_array((string) $division->kode, $allowed, true)) {
                    throw new HrisError('forbidden', 'Hanya Kepala Divisi yang bersangkutan atau HR dapat menandai roster.', 403);
                }
            }

            return $this->kelengkapan->tandai($d['bulan'], $d['divisi_id'], (bool) $d['selesai'],
                isset($d['berubah']) ? (int) $d['berubah'] : null, self::s($me['id']), self::s($me['name']));
        });
    }

    /** @return array<int,string>|null shift Divisi the caller plans; null = HR (all) */
    private function bolehDivisi(array $me): ?array
    {
        if ($this->lingkup->isHr($me)) {
            return null;
        }
        $divs = $this->lingkup->headDivisi($me);
        if ($divs === []) {
            throw new HrisError('forbidden', 'Roster hanya untuk HR dan Kepala Divisi.', 403);
        }

        return $divs;
    }

    private function assertDivisi(?array $boleh, string $divisi): void
    {
        if ($boleh !== null && ! in_array($divisi, $boleh, true)) {
            throw new HrisError('forbidden', 'Roster Divisi ini hanya untuk HR dan Kepala Divisinya.', 403);
        }
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['required', 'string', 'size:7'], 'divisi' => ['required', 'string', 'max:32']] + HrisHalaman::ATURAN);
        $grid = function () use ($me, $d) {
            $boleh = $this->bolehDivisi($me);
            $this->assertDivisi($boleh, $d['divisi']);

            return $this->roster->bulan($d['bulan'], $d['divisi']) + ['bolehDivisi' => $boleh];
        };
        if (! HrisHalaman::diminta($d)) {
            return $this->run($grid);
        }

        try {
            $hasil = $grid();
            $hal = HrisHalaman::potong(array_values($hasil['kru']), $d);
            $ids = array_flip(array_column($hal['data'], 'user_id'));
            // Coverage per day and shift over every crew member, for the header
            // of a grid that only holds one page of rows.
            $cakupan = [];
            foreach ($hasil['sel'] as $c) {
                $hari = (string) $c['d'];
                $kode = (string) $c['t'];
                $cakupan[$hari][$kode] = ($cakupan[$hari][$kode] ?? 0) + 1;
            }

            return ApiResponse::ok(array_merge($hasil, [
                'kru' => $hal['data'],
                'sel' => array_values(array_filter($hasil['sel'], fn ($c) => isset($ids[(string) $c['u']]))),
                'urutan' => array_map(fn ($k) => (string) $k['user_id'], array_values($hasil['kru'])),
                'cakupan' => (object) $cakupan,
            ]), $hal['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function simpan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['isi' => ['present', 'array', 'max:2000'], 'hapus' => ['present', 'array', 'max:2000'],
            'catatan' => ['nullable', 'string', 'max:255']]);

        return $this->run(fn () => $this->roster->simpan($this->bolehDivisi($me), $d['isi'], $d['hapus'],
            self::s($me['name']), self::s($me['id'] ?? ''), self::s($d['catatan'] ?? '')));
    }

    public function rekap(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['required', 'string', 'size:7'], 'divisi' => ['required', 'string', 'max:32']] + HrisHalaman::ATURAN);
        if (! HrisHalaman::diminta($d)) {
            return $this->run(function () use ($me, $d) {
                $this->assertDivisi($this->bolehDivisi($me), $d['divisi']);

                return $this->roster->rekap($d['bulan'], $d['divisi']);
            });
        }

        try {
            $this->assertDivisi($this->bolehDivisi($me), $d['divisi']);
            $rekap = $this->roster->rekap($d['bulan'], $d['divisi']);
            $hal = HrisHalaman::potong(array_values($rekap['kru']), $d);

            return ApiResponse::ok(array_merge($rekap, ['kru' => $hal['data']]), $hal['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** HR-only cleanup report: leave cells with no approved request behind them. */
    public function selisihCuti(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['required', 'string', 'size:7'], 'divisi' => ['required', 'string', 'max:32']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Laporan selisih cuti');

            return $this->roster->selisihCuti($d['bulan'], $d['divisi']);
        });
    }

    public function aturan(Request $r): JsonResponse
    {
        return $this->run(fn () => $this->roster->aturan());
    }

    public function simpanAturan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['maksBeruntun' => ['sometimes', 'integer'], 'jedaMin' => ['sometimes', 'integer']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Mengubah aturan roster');

            return $this->roster->simpanAturan($d, self::s($me['name']));
        });
    }

    public function saya(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['dari' => ['required', 'date_format:Y-m-d'], 'sampai' => ['required', 'date_format:Y-m-d']]);

        return $this->run(fn () => $this->roster->jadwalSaya(self::s($me['id']), $d['dari'], $d['sampai']));
    }

    /**
     * Kelola roster history tab (issue #346): append-only cell events with
     * filters, plus the shift changes waiting for the HR fallback decider.
     * Admin Modul HRIS (superadmin `*` included) only.
     */
    public function riwayat(Request $r): JsonResponse
    {
        $d = $r->validate([
            'tanggal_dari' => ['nullable', 'date_format:Y-m-d'],
            'tanggal_sampai' => ['nullable', 'date_format:Y-m-d'],
            'waktu_dari' => ['nullable', 'integer', 'min:1'],
            'waktu_sampai' => ['nullable', 'integer', 'min:1'],
            'divisi' => ['nullable', 'string', 'max:32'],
            'user' => ['nullable', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:120'],
            'sumber' => ['nullable', 'string', 'max:16'],
            'simpan_id' => ['nullable', 'string', 'max:32'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $me = $this->me($r);

        try {
            $uid = self::s($me['id'] ?? '');
            if ($uid === '' || ! $this->access->isModuleAdmin($uid, 'hris')) {
                throw new HrisError('forbidden', 'Riwayat roster hanya untuk Admin Modul HRIS.', 403);
            }
            $hasil = $this->riwayat->riwayat($d['tanggal_dari'] ?? null, $d['tanggal_sampai'] ?? null,
                isset($d['waktu_dari']) ? (int) $d['waktu_dari'] : null,
                isset($d['waktu_sampai']) ? (int) $d['waktu_sampai'] : null,
                $d['divisi'] ?? null, $d['user'] ?? null, $d['q'] ?? null, $d['sumber'] ?? null,
                (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? 20), $d['simpan_id'] ?? null);

            return ApiResponse::ok(['event' => $hasil['data'], 'menunggu_hr' => $this->ubah->antreanHr($me)], $hasil['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /**
     * Kelola roster activity (owner decision 2026-10-24): one row per roster
     * save by a Kepala Divisi or HR, newest first; the cells of one save are
     * `kelola/roster/riwayat?simpan_id=`. Admin Modul HRIS only.
     */
    public function aktivitas(Request $r): JsonResponse
    {
        $d = $r->validate([
            'bulan' => ['nullable', 'string', 'size:7'],
            'divisi' => ['nullable', 'string', 'max:32'],
            'peran' => ['nullable', 'string', 'in:HR,KEPALA'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $me = $this->me($r);

        try {
            $uid = self::s($me['id'] ?? '');
            if ($uid === '' || ! $this->access->isModuleAdmin($uid, 'hris')) {
                throw new HrisError('forbidden', 'Aktivitas roster hanya untuk Admin Modul HRIS.', 403);
            }
            $hasil = $this->riwayat->aktivitas($d['bulan'] ?? null, $d['divisi'] ?? null, $d['peran'] ?? null,
                (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? 20));

            return ApiResponse::ok(['simpan' => $hasil['data']], $hasil['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
