<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisDelegasiService;
use App\Modules\Hris\Services\HrisLingkup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/kelola/delegasi (F12): approval delegation while a Kepala
 * Divisi is away. HR only, for reads and writes; a Kepala Divisi cannot
 * delegate by themself. Every rule lives in HrisDelegasiService.
 */
final class HrisDelegasiController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisDelegasiService $delegasi,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me) {
            $this->lingkup->assertHr($me, 'Delegasi persetujuan');

            return $this->delegasi->list($r->query('status'), $r->query('divisi'));
        });
    }

    /** Divisions with their heads (leave status included) for the create form. */
    public function kepala(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me) {
            $this->lingkup->assertHr($me, 'Delegasi persetujuan');

            return $this->delegasi->kepalaDivisi();
        });
    }

    public function store(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me) {
            $this->lingkup->assertHr($me, 'Delegasi persetujuan');

            return $this->delegasi->buat($r->only(['divisi', 'kepala_user_id', 'wakil_user_id', 'mulai', 'sampai', 'alasan']),
                self::s($me['name'] ?? ''));
        }, 201);
    }

    public function batal(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me, $id) {
            $this->lingkup->assertHr($me, 'Delegasi persetujuan');

            return $this->delegasi->batal($id, $r->input('alasan'), self::s($me['name'] ?? ''));
        });
    }
}
