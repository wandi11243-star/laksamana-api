<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisKeputusanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/hris/kelola/keputusan — badge counts of the Kotak keputusan. */
final class HrisKeputusanController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisKeputusanService $keputusan)
    {
        parent::__construct($access);
    }

    public function jumlah(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->keputusan->jumlah($me));
    }
}
