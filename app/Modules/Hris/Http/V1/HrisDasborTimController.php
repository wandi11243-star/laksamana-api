<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisDasborTimService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HrisDasborTimController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisDasborTimService $service)
    {
        parent::__construct($access);
    }

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $filters = $request->validate(['divisi' => ['nullable', 'string', 'max:40'], 'jenis' => ['nullable', 'in:SEMUA,KARYAWAN,PEKERJA_HARIAN']]);

        return $this->run(fn () => $this->service->ringkasan($me, $filters['divisi'] ?? null, $filters['jenis'] ?? 'SEMUA'));
    }
}
