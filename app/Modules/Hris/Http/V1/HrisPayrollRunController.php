<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisJejakAkses;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisRunHalaman;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /api/v1/hris/payroll/run — monthly payroll runs: HR drafts from
 * structures + approved overtime/claims + per-line attendance + rapel + THR
 * window, HR, Finance and the owner each approve bound to sidik_draf
 * (any order; the third approval locks with an immutable per-(run,user)
 * snapshot), and the bank file + xlsx export read that frozen
 * snapshot only. Controllers validate shapes; the service owns the rules.
 */
final class HrisPayrollRunController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisPayrollRunService $payroll,
    ) {
        parent::__construct($access);
    }

    public function baca(Request $r, string $bulan): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(HrisHalaman::ATURAN);
        if (! HrisHalaman::diminta($d)) {
            return $this->run(fn () => $this->payroll->baca($me, $bulan));
        }

        try {
            $hasil = HrisRunHalaman::buat($this->payroll->baca($me, $bulan), $d);

            return ApiResponse::ok($hasil['data'], $hasil['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function tahun(Request $r, string $tahun): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->payroll->tahun($me, (int) $tahun));
    }

    public function susun(Request $r, string $bulan): JsonResponse
    {
        $d = $r->validate([
            'hari_raya' => ['nullable', 'date_format:Y-m-d'],
            'baris' => ['nullable', 'array', 'max:500'],
            'baris.*.user_id' => ['required', 'string', 'max:64'],
            'baris.*.hadir' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'baris.*.hari_kerja' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'baris.*.prorata_hari' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'baris.*.telat_kali' => ['nullable', 'integer', 'min:0', 'max:31'],
            'baris.*.alpa_hari' => ['nullable', 'integer', 'min:0', 'max:31'],
            'baris.*.masa_kerja_bulan' => ['nullable', 'numeric', 'min:0', 'max:600'],
            'baris.*.thr_manual' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'baris.*.tambahan' => ['nullable', 'array', 'max:10'],
            'baris.*.tambahan.*.nama' => ['required', 'string', 'max:64'],
            'baris.*.tambahan.*.nominal' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'baris.*.tambahan.*.kompensasi_cuti_hari' => ['nullable', 'integer', 'min:1', 'max:365'],
            'baris.*.potongan_lain' => ['nullable', 'array', 'max:10'],
            'baris.*.potongan_lain.*.nama' => ['required', 'string', 'max:64'],
            'baris.*.potongan_lain.*.nominal' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->payroll->susun($me, $bulan, $d));
    }

    public function setuju(Request $r, string $bulan): JsonResponse
    {
        $d = $r->validate([
            'peran' => ['required', 'string', 'in:hr,finance,owner'],
            'sidik' => ['required', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->payroll->setuju($me, $bulan, $d));
    }

    public function kembalikan(Request $r, string $bulan): JsonResponse
    {
        $d = $r->validate([
            'catatan' => ['required', 'string', 'max:255'],
            'peran' => ['nullable', 'string', 'in:finance,owner'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->payroll->kembalikan($me, $bulan, $d));
    }

    public function rapel(Request $r, string $bulan): JsonResponse
    {
        $d = $r->validate([
            'user_id' => ['required', 'string', 'max:64'],
            'selisih' => ['required', 'numeric'],
            'alasan' => ['nullable', 'string', 'max:255'],
        ]);
        $me = $this->me($r);

        return $this->run(fn () => $this->payroll->rapel($me, $bulan, $d));
    }

    public function bank(Request $r, string $bulan): JsonResponse|StreamedResponse|Response
    {
        $me = $this->me($r);

        try {
            $csv = $this->payroll->bankCsv($me, $bulan);
            app(HrisJejakAkses::class)->catat($me, 'unduh_bank', '', ['bulan' => $bulan]);

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => "attachment; filename=\"bank-{$bulan}.csv\"",
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function export(Request $r, string $bulan): JsonResponse|StreamedResponse|Response
    {
        $me = $this->me($r);

        try {
            $xlsx = $this->payroll->exportXlsx($me, $bulan);
            app(HrisJejakAkses::class)->catat($me, 'unduh_gaji', '', ['bulan' => $bulan]);

            return response($xlsx, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"payroll-{$bulan}.xlsx\"",
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
