<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/payroll — salary structures + versioned settings.
 * Structures and settings are HR-only; crew read their own structure via
 * `saya`. Controllers validate shapes only; ranges live in the service.
 */
final class HrisPayrollStrukturController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisPayrollStrukturService $struktur,
        private readonly HrisLingkup $lingkup,
    ) {
        parent::__construct($access);
    }

    // ------------------------------------------------------------ pengaturan

    public function pengaturan(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            $this->lingkup->assertHr($me, 'Melihat pengaturan payroll');

            return $this->struktur->pengaturan();
        });
    }

    public function pengaturanKru(): JsonResponse
    {
        return $this->run(fn () => $this->struktur->pengaturanKru());
    }

    public function simpanPengaturan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Menyimpan pengaturan payroll');
        $d = $r->validate([
            'tarifLemburJam' => ['nullable', 'integer', 'min:0'],
            'maksLemburJamHari' => ['nullable', 'numeric', 'min:0'],
            'pembagiJam' => ['nullable', 'integer'],
            'overtimeLeaveJam' => ['nullable', 'numeric', 'min:0'],
            'pembulatan' => ['nullable', 'string', 'max:16'],
            'plafonKlaim' => ['nullable'],
            'overtimeLeaveBerlakuBulan' => ['nullable', 'integer'],
            'hariKerjaSebulan' => ['nullable', 'integer'],
            'daftarBank' => ['nullable', 'array'],
            'thrHMinus' => ['nullable', 'integer', 'min:0'],
            'bankUtama' => ['nullable', 'string', 'max:64'],
            'dendaProbation' => ['nullable', 'array'],
            'jabatanEligible' => ['nullable', 'array'],
            'terPerTahun' => ['nullable', 'array'],
            'bpjsPerTahun' => ['nullable', 'array'],
        ]);

        return $this->run(function () use ($me, $d) {
            return $this->struktur->simpanPengaturan(
                array_filter($d, fn ($v) => $v !== null), self::s($me['name']));
        });
    }

    // -------------------------------------------------------------- struktur

    public function struktur(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['user_id' => ['required', 'string', 'max:64']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Melihat struktur gaji');

            return $this->struktur->struktur($d['user_id']);
        });
    }

    public function simpanStruktur(Request $r, string $user_id): JsonResponse
    {
        $me = $this->me($r);
        $this->lingkup->assertHr($me, 'Menyimpan struktur gaji');
        $d = $r->validate([
            'pokok' => ['nullable', 'numeric', 'min:0'],
            'tunjangan' => ['nullable', 'array', 'max:20'],
            'tunjangan.*.nama' => ['required', 'string', 'max:64'],
            'tunjangan.*.nominal' => ['required', 'numeric', 'min:0'],
            'tunjangan.*.kena_pajak' => ['nullable', 'boolean'],
            'tunjangan.*.kena_bpjs' => ['nullable', 'boolean'],
            'bank_nama' => ['nullable', 'string', 'max:64'],
            'bank_no' => ['nullable', 'string', 'max:64'],
            'npwp' => ['nullable', 'string', 'max:32'],
            'ptkp' => ['nullable', 'string', 'max:8'],
            'probation' => ['nullable', 'boolean'],
        ]);

        return $this->run(function () use ($me, $user_id, $d) {
            return $this->struktur->simpanStruktur($user_id,
                array_filter($d, fn ($v) => $v !== null), self::s($me['name']));
        });
    }

    /** Crew read-only preview of their own structure (ESS). */
    public function strukturSaya(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->struktur->struktur(self::s($me['id'])));
    }
}
