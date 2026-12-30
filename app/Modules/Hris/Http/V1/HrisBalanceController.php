<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\CutiEntitlement;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisLingkup;
use App\Support\Api\ApiResponse;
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
     *
     * With page/per_page the answer is one page: q, divisi, hangus, urut and
     * arah filter and sort on the server, `meta.ringkasan` counts everyone in
     * scope. Without them q/divisi/hangus/urut still apply (used by export).
     */
    public function index(Request $r): JsonResponse
    {
        $d = $r->validate([
            'user' => ['nullable', 'string', 'max:64'],
            'semua' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:120'],
            'divisi' => ['nullable', 'string', 'max:64'],
            'hangus' => ['nullable', 'boolean'],
            'urut' => ['nullable', 'in:nama,cuti,ph,hangus'],
            'arah' => ['nullable', 'in:asc,desc'],
        ] + HrisHalaman::ATURAN);
        $me = $this->me($r);

        try {
            $req = self::s($d['user'] ?? '');
            if ($req === '' && $r->boolean('semua') && $this->lingkup->isHr($me)) {
                $ids = array_map(fn ($p) => (string) $p['id'], $this->lingkup->daftarPengguna($me));
            } else {
                $ids = $this->lingkup->scopeUsers($me, $req === '' ? null : $req) ?? [self::s($me['id'])];
            }

            $semua = $this->barisSaldo(array_values(array_unique($ids)));
            if (! HrisHalaman::diminta($d) && ! array_intersect_key($d, array_flip(['q', 'divisi', 'hangus', 'urut']))) {
                return ApiResponse::ok($semua);
            }

            $divisi = [];
            // The directory is for HR and division heads; crew read only themselves.
            $direktori = $this->lingkup->isHr($me) || $this->lingkup->isHead($me) ? $this->lingkup->daftarPengguna($me) : [];
            foreach ($direktori as $p) {
                if (self::s($p['divisi'] ?? '') !== '') {
                    $divisi[(string) $p['id']] = self::s($p['divisi']);
                }
            }
            $semua = array_map(fn (array $b) => $b + ['divisi' => $divisi[$b['user_id']] ?? ''], $semua);
            $tersaring = $this->saringSaldo($semua, $d, $r->boolean('hangus'));
            if (! HrisHalaman::diminta($d)) {
                return ApiResponse::ok($tersaring);
            }

            $hasil = HrisHalaman::potong($tersaring, $d);
            $opsi = array_values(array_unique(array_filter(array_column($semua, 'divisi'))));
            sort($opsi, SORT_NATURAL | SORT_FLAG_CASE);

            return ApiResponse::ok($hasil['data'], $hasil['meta'] + [
                'ringkasan' => [
                    'orang' => count($semua),
                    'cuti' => array_sum(array_map(fn (array $b) => $b['CUTI']['saldo'], $semua)),
                    'ph' => array_sum(array_map(fn (array $b) => $b['PH']['saldo'], $semua)),
                    'hangus' => count(array_filter($semua, fn (array $b) => $this->akanHangus($b))),
                ],
                'divisi' => $opsi,
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /**
     * @param  array<int,array<string,mixed>>  $rows
     * @param  array<string,mixed>  $d
     * @return array<int,array<string,mixed>>
     */
    private function saringSaldo(array $rows, array $d, bool $hanyaHangus): array
    {
        $cari = mb_strtolower(self::s($d['q'] ?? ''));
        $divisi = self::s($d['divisi'] ?? '');
        $rows = array_values(array_filter($rows, fn (array $b) => ($cari === ''
                || str_contains(mb_strtolower($b['nama'].' '.$b['user_id']), $cari))
            && ($divisi === '' || $b['divisi'] === $divisi)
            && (! $hanyaHangus || $this->akanHangus($b))));

        $urut = self::s($d['urut'] ?? 'nama');
        $arah = self::s($d['arah'] ?? 'asc') === 'desc' ? -1 : 1;
        $nilai = fn (array $b) => match ($urut) {
            'cuti' => $b['CUTI']['saldo'],
            'ph' => $b['PH']['saldo'],
            'hangus' => $this->kedaluwarsaTerdekat($b),
            default => mb_strtolower($b['nama']),
        };
        usort($rows, fn (array $a, array $b) => ($nilai($a) <=> $nilai($b)) * $arah
            ?: (mb_strtolower($a['nama']) <=> mb_strtolower($b['nama'])) ?: ($a['user_id'] <=> $b['user_id']));

        return $rows;
    }

    /** Nearest PH expiry; people without one sort last. */
    private function kedaluwarsaTerdekat(array $baris): string
    {
        $tanggal = [];
        foreach ($baris['PH']['hangus_dekat'] as $h) {
            $t = self::s($h['kedaluwarsa'] ?? $h['tanggal'] ?? '');
            if ($t !== '') {
                $tanggal[] = $t;
            }
        }

        return $tanggal === [] ? '9999-12-31' : min($tanggal);
    }

    /** Same window as the screen: PH expiring within 14 days, today (WIB) included. */
    private function akanHangus(array $baris): bool
    {
        $kini = now('Asia/Jakarta');
        $hariIni = $kini->toDateString();
        $batas = $kini->copy()->addDays(14)->toDateString();
        foreach ($baris['PH']['hangus_dekat'] as $h) {
            $t = self::s($h['kedaluwarsa'] ?? $h['tanggal'] ?? '');
            if ($t !== '' && $t >= $hariIni && $t <= $batas) {
                return true;
            }
        }

        return false;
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
