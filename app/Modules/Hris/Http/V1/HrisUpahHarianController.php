<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisUpahHarianService;
use App\Support\Api\ApiResponse;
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
        $d = $r->validate(['jenis' => ['nullable', 'string', 'max:20']] + HrisHalaman::ATURAN);
        if (! HrisHalaman::diminta($d)) {
            return $this->run(fn () => $this->service->minggu($me, $senin));
        }

        try {
            $minggu = $this->service->minggu($me, $senin);
            $semua = $minggu['tujuan'];
            $perJenis = array_count_values(array_map(fn ($t) => strtoupper((string) $t['jenis']), $semua));
            $jenis = strtoupper((string) ($d['jenis'] ?? ''));
            $rows = $jenis === '' ? $semua : array_values(array_filter($semua, fn ($t) => strtoupper((string) $t['jenis']) === $jenis));
            // Destinations with money to send come first; the zero ones close the list.
            $rows = [...array_filter($rows, fn ($t) => $t['total'] > 0), ...array_filter($rows, fn ($t) => $t['total'] == 0)];
            $hal = HrisHalaman::potong($rows, $d);

            return ApiResponse::ok(array_merge($minggu, ['tujuan' => $hal['data']]),
                $hal['meta'] + ['semua' => count($semua), 'per_jenis' => (object) $perJenis]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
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
