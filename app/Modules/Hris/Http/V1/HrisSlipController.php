<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisSlipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1/hris/slip + /api/v1/hris/payroll/laporan — payslip ESS and the HR
 * month report, both read from the frozen Task 5 snapshots. Controllers
 * validate shapes; the service owns the self gate, the division filter and
 * the audit rows.
 */
final class HrisSlipController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisSlipService $slip,
    ) {
        parent::__construct($access);
    }

    public function slip(Request $r): JsonResponse
    {
        $d = $r->validate([
            'bulan' => ['required', 'date_format:Y-m'],
            'user_id' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->slip->slip($me, $d['bulan'], $d['user_id'] ?? null));
    }

    public function pdf(Request $r): Response
    {
        $d = $r->validate([
            'bulan' => ['required', 'date_format:Y-m'],
            'user_id' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        try {
            $pdf = $this->slip->pdf($me, $d['bulan'], $d['user_id'] ?? null);

            return response($pdf, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "attachment; filename=\"slip-gaji-{$d['bulan']}.pdf\"",
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function laporan(Request $r): JsonResponse
    {
        $d = $r->validate([
            'bulan' => ['required', 'date_format:Y-m'],
            'divisi' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->slip->laporan($me, $d['bulan'], $d['divisi'] ?? null));
    }
}
