<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKarirUndanganService;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisLingkup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/hris/karir/undangan — personal career links, HR or superadmin only. */
final class HrisKarirUndanganController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisKarirUndanganService $undangan,
        private readonly HrisLingkup $lingkup,
    ) {
        parent::__construct($access);
    }

    /** Gate first, so crew get 403 rather than a validation error. */
    private function hr(Request $r, string $apa): array
    {
        $me = $this->me($r);
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HR atau superadmin.', 403);
        }

        return $me;
    }

    public function index(Request $r): JsonResponse
    {
        try {
            $this->hr($r, 'Melihat undangan');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['kandidat_id' => ['nullable', 'string', 'max:32'], 'lamaran_id' => ['nullable', 'string', 'max:32']]);

        return $this->run(fn () => $this->undangan->daftar(self::s($d['kandidat_id'] ?? ''), self::s($d['lamaran_id'] ?? '')));
    }

    /** Count for the badge on the Rekrutmen menu. */
    public function ringkas(Request $r): JsonResponse
    {
        try {
            $this->hr($r, 'Melihat ringkasan karir');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return $this->run(fn () => ['lamaran_baru' => HrisLamaranService::jumlahWebsiteBaru()]);
    }

    public function store(Request $r): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Membuat undangan');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['tujuan' => ['required', 'in:LAMAR,LENGKAPI'], 'kandidat_id' => ['required', 'string', 'max:32'],
            'lowongan_id' => ['nullable', 'string', 'max:32'], 'lamaran_id' => ['nullable', 'string', 'max:32']]);

        return $this->run(fn () => $this->undangan->buat($me, $d), 201);
    }

    public function cabut(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mencabut undangan');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return $this->run(fn () => $this->undangan->cabut($me, $id));
    }
}
