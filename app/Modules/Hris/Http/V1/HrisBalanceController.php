<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\CutiEntitlement;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisLingkup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris — leave/PH balances (L2). The ledger is append-only;
 * saldo = SUM(delta). FIFO, expiry and transition rules live in
 * HrisBalanceService; this controller only scopes and validates.
 */
final class HrisBalanceController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisBalanceService $saldo,
        private readonly HrisLingkup $lingkup,
        private readonly CutiEntitlement $jatah,
        private readonly AccountRepository $users,
    ) {
        parent::__construct($access);
    }

    /** Own balances with the nearest PH expiry and the CUTI quota. */
    public function mine(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->saldo->ringkas(
            self::s($me['id']), $this->jatah->jatahTahunan(self::s($me['id']))));
    }

    /**
     * Balances, scoped by Lingkup (?user= for HR/heads; HR without a filter
     * sees their own). ?semua=1 lets HR fetch every active person (the same
     * set as /hris/pengguna) in one call; ?user= wins over it, and it is
     * ignored for non-HR.
     */
    public function index(Request $r): JsonResponse
    {
        $d = $r->validate([
            'user' => ['nullable', 'string', 'max:64'],
            'semua' => ['nullable', 'boolean'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d, $r) {
            $req = self::s($d['user'] ?? '');
            if ($req === '' && $r->boolean('semua') && $this->lingkup->isHr($me)) {
                $ids = array_map(fn ($p) => (string) $p['id'], $this->lingkup->daftarPengguna($me));
            } else {
                $ids = $this->lingkup->scopeUsers($me, $req === '' ? null : $req) ?? [self::s($me['id'])];
            }

            return $this->barisSaldo(array_values(array_unique($ids)));
        });
    }

    /**
     * Balance rows for many people in a fixed number of queries.
     *
     * @param  array<int,string>  $ids
     */
    private function barisSaldo(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ringkas = $this->saldo->ringkasBanyak($ids, $this->jatah->jatahTahunanBanyak($ids));
        try {
            $nama = $this->users->namesByIds($ids);
        } catch (\Throwable) {
            $nama = [];
        }
        $out = [];
        foreach ($ids as $uid) {
            $out[] = ['user_id' => $uid, 'nama' => ($nama[$uid] ?? '') !== '' ? $nama[$uid] : $uid]
                + $ringkas[$uid];
        }

        return $out;
    }

    /** Ledger history for one person, scoped by Lingkup (C2 riwayat mutasi). */
    public function mutations(Request $r): JsonResponse
    {
        $d = $r->validate(['user' => ['nullable', 'string', 'max:64']]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d) {
            $req = self::s($d['user'] ?? '');
            if ($req === '') {
                $req = self::s($me['id']);
            }
            $this->lingkup->assertCanSee($me, $req);

            return ['user_id' => $req, 'nama' => $this->nama($req),
                'mutasi' => $this->saldo->riwayat($req)];
        });
    }

    private function nama(string $userId): string
    {
        try {
            $u = $this->users->userById($userId);

            return $u ? (string) ($u['name'] ?? $userId) : ($this->users->archivedName($userId) ?? $userId);
        } catch (\Throwable) {
            return $userId;
        }
    }

    /** HR manual adjustment (positive or negative, reason required). */
    public function adjust(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Menyesuaikan saldo');
        $d = $r->validate([
            'user' => ['required', 'string', 'max:64'],
            'jenis' => ['required', 'string', 'max:8'],
            'delta' => ['required', 'integer', 'min:-365', 'max:365'],
            'catatan' => ['required', 'string', 'max:255'],
        ]);

        return $this->run(function () use ($me, $d) {
            $this->saldo->adjust(self::s($me['name']), self::s($d['user']),
                self::s($d['jenis']), (int) $d['delta'], self::s($d['catatan']));

            return $this->saldo->ringkas(self::s($d['user']),
                $this->jatah->jatahTahunan(self::s($d['user'])));
        });
    }

    /** Correct one PH earn batch's expiry (row id from mutations). HR only. */
    public function koreksiKedaluwarsa(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Mengoreksi kedaluwarsa');
        $d = $r->validate([
            'mutasi_id' => ['required', 'string', 'max:64'],
            'kedaluwarsa' => ['nullable', 'string', 'max:10'],
            'catatan' => ['required', 'string', 'max:255'],
        ]);

        return $this->run(function () use ($me, $d) {
            $row = $this->saldo->koreksiKedaluwarsa(self::s($me['name']), self::s($d['mutasi_id']),
                array_key_exists('kedaluwarsa', $d) && $d['kedaluwarsa'] !== null ? self::s($d['kedaluwarsa']) : null,
                self::s($d['catatan']));

            return ['mutasi_id' => (string) $row->id,
                'kedaluwarsa' => $row->kedaluwarsa?->format('Y-m-d')];
        });
    }

    /** Bulk opening-balance import from pasted rows or an uploaded .json/.csv file. HR only. */
    public function import(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Mengimpor saldo');
        $d = $r->validate([
            'mutasi' => ['nullable', 'array', 'max:500'],
            'mutasi.*.user' => ['nullable', 'string', 'max:64'],
            'mutasi.*.jenis' => ['nullable', 'string', 'max:8'],
            'mutasi.*.jumlah' => ['nullable', 'integer'],
            'mutasi.*.tanggal' => ['nullable', 'string', 'max:10'],
            'mutasi.*.kedaluwarsa' => ['nullable', 'string', 'max:10'],
            'mutasi.*.catatan' => ['nullable', 'string', 'max:255'],
            'mutasi.*.kunci' => ['nullable', 'string', 'max:96'],
            'file' => ['nullable', 'file', 'max:2048', 'mimetypes:text/csv,application/json,text/plain'],
            'coba' => ['nullable', 'boolean'],
        ]);

        return $this->run(function () use ($me, $d, $r) {
            $rows = $d['mutasi'] ?? [];
            if ($r->hasFile('file')) {
                $f = $r->file('file');
                $rows = HrisBalanceService::parseFile(
                    (string) file_get_contents($f->getRealPath()), (string) $f->getClientOriginalName());
            }

            return $this->saldo->impor(is_array($rows) ? $rows : [], self::s($me['name']), (bool) ($d['coba'] ?? false));
        });
    }
}
