<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisTimOtomatisService;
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

        return $this->run(function () use ($me) {
            $this->lingkup->assertHr($me, 'Tim otomatis');

            return ['label' => (object) $this->tim->label(), 'baris' => $this->tim->pratinjau()];
        });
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
