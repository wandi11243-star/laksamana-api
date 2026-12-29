<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisTimOtomatisService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/kelola/tim-otomatis — Tim from Divisi + Jabatan, HR only.
 * GET previews, PUT label saves labels per Jabatan, POST terapkan writes the
 * Tim of the Users HR picked (losses need a per-User confirmation).
 */
final class HrisTimOtomatisController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisTimOtomatisService $tim,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['beda' => ['nullable', 'boolean']] + HrisHalaman::ATURAN);

        try {
            $this->lingkup->assertHr($me, 'Tim otomatis');
            $semua = $this->tim->pratinjau();
            $label = (object) $this->tim->label();
            if (! HrisHalaman::diminta($d)) {
                return ApiResponse::ok(['label' => $label, 'baris' => $semua]);
            }
            $berbeda = array_values(array_filter($semua, fn ($b) => ! $b['sama'] && $b['tim_usulan'] !== null));
            $tampil = ! empty($d['beda']) ? array_values(array_filter($semua, fn ($b) => ! $b['sama'])) : $semua;
            $hal = HrisHalaman::potong($tampil, $d);
            // "Select all without lost access" reaches rows on other pages.
            $aman = array_values(array_map(
                fn ($b) => ['user_id' => $b['user_id'], 'nama' => $b['nama']],
                array_filter($berbeda, fn ($b) => empty($b['dampak']['ada_yang_hilang'])),
            ));

            return ApiResponse::ok(['label' => $label, 'baris' => $hal['data']],
                $hal['meta'] + ['semua' => count($semua), 'berbeda' => count($berbeda), 'aman' => $aman]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function label(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['label' => ['required', 'array', 'max:500'], 'label.*' => ['nullable', 'string', 'max:200']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Label Tim jabatan');

            return ['label' => (object) $this->tim->simpanLabel($d['label'], self::s($me['name'] ?? ''))];
        });
    }

    public function terapkan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['user_ids' => ['required', 'array', 'min:1', 'max:500'], 'user_ids.*' => ['string', 'max:64'],
            'izinkan_hilang' => ['nullable', 'array', 'max:500'], 'izinkan_hilang.*' => ['string', 'max:64']]);

        return $this->run(function () use ($me, $d) {
            $this->lingkup->assertHr($me, 'Menerapkan Tim');

            return ['hasil' => $this->tim->terapkan($d['user_ids'], $d['izinkan_hilang'] ?? [], self::s($me['name'] ?? ''))];
        });
    }
}
