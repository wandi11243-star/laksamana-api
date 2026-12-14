<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Services\HrisDwKoreksiService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKoreksiAbsenService;
use App\Modules\Hris\Services\KoreksiFoto;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The evidence photo of a correction: its owner and whoever may decide it. */
final class HrisKoreksiFotoController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisKoreksiAbsenService $karyawan,
        private readonly HrisDwKoreksiService $dw,
    ) {
        parent::__construct($access);
    }

    public function foto(Request $r, string $id): Response
    {
        $me = $this->me($r);
        try {
            $row = HrisKoreksiAbsen::query()->find($id)
                ?? throw new HrisError('not_found', 'Koreksi tidak ada.', 404);
            $this->pastikanBoleh($me, $row);
            $path = KoreksiFoto::path((string) $row->id)
                ?? throw new HrisError('not_found', 'Foto tidak ada.', 404);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }

    /** @param array<string,mixed> $me */
    private function pastikanBoleh(array $me, HrisKoreksiAbsen $row): void
    {
        if ((string) $row->user_id === (string) ($me['id'] ?? '')) {
            return;
        }
        if (HrisDwAkun::dwIdDari((string) $row->user_id) !== null) {
            $this->dw->assertBoleh($me, 'Melihat foto koreksi');

            return;
        }
        try {
            $this->karyawan->detailKelola($me, (string) $row->id);
        } catch (HrisError) {
            // Not HR: a head who may decide this request sees it too.
            $this->karyawan->detailPemutus($me, (string) $row->id);
        }
    }
}
