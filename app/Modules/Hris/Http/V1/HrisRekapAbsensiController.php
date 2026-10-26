<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisMealService;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HrisRekapAbsensiController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisLingkup $lingkup,
        private readonly HrisRekapAbsensiService $rekap, private readonly HrisMealService $meal)
    {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['required', 'date_format:Y-m'], 'divisi_id' => ['nullable', 'string', 'max:26']]);

        return $this->run(function () use ($me, $d) {
            if ($this->lingkup->isHr($me)) {
                return $this->rekap->rekap($d['bulan'], null, $d['divisi_id'] ?? null);
            }
            if (! $this->lingkup->isHead($me)) {
                throw new HrisError('forbidden', 'Rekap absensi hanya untuk HR dan Kepala Divisi.', 403);
            }
            $codes = $this->lingkup->headDivisi($me);
            $divisions = HrisDivisi::query()->whereIn('kode', $codes)->get(['id', 'kode']);
            $ids = $divisions->pluck('id')->map(fn ($id) => (string) $id)->all();
            if (($d['divisi_id'] ?? '') !== '' && ! in_array($d['divisi_id'], $ids, true)) {
                throw new HrisError('forbidden', 'Tidak berhak melihat Divisi ini.', 403);
            }

            return $this->rekap->rekap($d['bulan'], $ids, $d['divisi_id'] ?? null);
        });
    }

    public function lock(Request $r, string $bulan): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $bulan) {
            $this->lingkup->assertHr($me, 'Mengunci periode');

            return $this->meal->kunci($bulan, self::s($me['name']));
        });
    }
}
