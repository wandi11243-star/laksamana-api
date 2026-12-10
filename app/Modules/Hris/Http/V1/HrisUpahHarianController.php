<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisUpahHarianService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class HrisUpahHarianController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisUpahHarianService $service,
    ) {
        parent::__construct($access);
    }

    public function baca(Request $r, string $senin): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->service->minggu($me, $senin));
    }

    public function tandai(Request $r, string $senin): JsonResponse
    {
        $d = $r->validate([
            'kunci' => ['required', 'string', 'max:120'],
            'nyala' => ['required', 'boolean'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->service->tandai($me, $senin, $d));
    }

    public function setujui(Request $r, string $senin): JsonResponse
    {
        $d = $r->validate([
            'ajuan_ids' => ['required', 'array', 'min:1', 'max:200'],
            'ajuan_ids.*' => ['required', 'string', 'max:32'],
            'nyala' => ['required', 'boolean'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->service->setujui($me, $senin, $d));
    }

    public function export(Request $r, string $senin): JsonResponse|Response
    {
        $me = $this->me($r);

        try {
            $csv = $this->service->csv($me, $senin);

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"upah-harian-{$senin}.csv\"",
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
