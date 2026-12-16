<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Services\HrisAksesHalaman;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisDelegasiService;
use App\Modules\Hris\Services\HrisDwKehadiranService;
use App\Modules\Hris\Services\HrisIzinAbsen;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisPengumumanService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris — the crew surface: punch-screen bootstrap, punching in/out,
 * and punch history. The subject is always the token holder; history is
 * scoped by Lingkup (sendiri/divisi/semua) on the server.
 */
final class HrisMeController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisAttendanceService $hadir,
        private readonly HrisLingkup $lingkup,
        private readonly HrisPerhatianService $perhatian,
        private readonly HrisPengumumanService $pengumuman,
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisSettingsService $settings,
        private readonly HrisDelegasiService $delegasi,
        private readonly HrisDwKehadiranService $dwAbsen,
        private readonly HrisAksesHalaman $aksesHalaman,
    ) {
        parent::__construct($access);
    }

    /** Punch-screen bootstrap: shift, today's punches, locations, server time. */
    public function today(Request $r): JsonResponse
    {
        $me = $this->me($r);
        // #427: tell the crew app whether this login is a Pekerja Harian (it then shows the DW menu).
        $dwId = HrisDwAkun::dwIdDari((string) ($me['id'] ?? ''));

        $layar = $this->hadir->meToday($me);
        // A DW also gets today's assignments with their kehadiran and whether punching is on.
        $tambahanDw = $dwId !== null
            ? $this->dwAbsen->untukLayar($dwId, (string) $layar['tgl'], (int) $layar['waktuServer'], $layar['shift'] ?? null)
            : [];

        return ApiResponse::ok($layar + $tambahanDw
            + ['jenis' => $dwId !== null ? 'DW' : 'KARYAWAN', 'dw_id' => $dwId, 'nama' => (string) ($me['name'] ?? '')]
            + ['perhatian' => $this->perhatian->untuk($me)]
            + ['lingkup' => $this->lingkup->lingkup($me)]
            // F12: Kepala steps this user decides as a wakil. The Lingkup stays
            // `sendiri`; the crew app shows the approval queue when this is non-empty.
            + ['mewakili' => array_map(fn (array $d) => ['divisi' => $d['divisi'], 'divisi_nama' => $d['divisi_nama'],
                'kepala_nama' => $d['kepala_nama'], 'sampai' => $d['sampai']],
                $this->delegasi->aktifUntukWakil((string) ($me['id'] ?? '')))]
            + ['bolehKelola' => $this->access->isModuleAdmin((string) ($me['id'] ?? ''), 'hris')]
            + ['bolehUbahAbsen' => app(HrisIzinAbsen::class)->punya($me['id'] ?? '')]
            + ['bolehFinance' => $this->lingkup->isFinance($me)]
            + ['bolehPengumuman' => $this->pengumuman->bolehKelola($me)]
            + ['bolehSetujuRekrutmen' => $this->lingkup->isPenyetujuRekrutmen($me) || $this->access->isSuperadmin((string) ($me['id'] ?? ''))]
            + ['bolehAturKomponen' => $this->access->isModuleAdmin((string) ($me['id'] ?? ''), 'hris')]
            // Kelola Akses per page: paths the HRIS app hides for this login.
            + ['halamanDitutup' => $this->aksesHalaman->ditutup((string) ($me['id'] ?? ''))]);
    }

    /** Read-only active employee directory for crew (name, position, division only). */
    public function direktori(Request $r): JsonResponse
    {
        $this->me($r);

        return $this->run(fn () => $this->karyawan->direktori());
    }

    /** Punch in or out. */
    public function punch(Request $r): JsonResponse
    {
        $d = $r->validate([
            'arah' => ['required', 'string', 'max:8'],
            'lat' => ['nullable', 'numeric'],
            'lng' => ['nullable', 'numeric'],
            'akurasi' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'descriptor' => ['nullable', 'array', 'min:32', 'max:1024'],
            'model' => ['nullable', 'string', 'max:64'],
            'buktiWajah' => ['nullable', 'string', 'max:32768'],
            'foto' => ['nullable', 'string', 'max:7000000'],
            'alasan' => ['nullable', 'string', 'max:255'],
        ]);
        $me = $this->me($r);
        try {
            $out = $this->hadir->recordPunch($me, $d);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        // A repeated MASUK answers 200: tapping twice on a slow signal is
        // not an error (and not a creation either).
        return ApiResponse::ok($out, [], ! empty($out['duplikat']) ? 200 : 201);
    }

    /** Punch history, scoped by Lingkup. Non-HR/non-heads are forced to their own rows. */
    public function punches(Request $r): JsonResponse
    {
        $d = $r->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'user' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d) {
            $req = self::s($d['user'] ?? '');
            $scope = $this->lingkup->scopeUsers($me, $req === '' ? null : $req);

            return $this->hadir->punches($scope, $d['from'], $d['to'],
                $this->lingkup->lingkup($me) !== 'sendiri');
        });
    }

    /** Monthly attendance log for one user (the Riwayat screen). */
    public function riwayat(Request $r): JsonResponse
    {
        $d = $r->validate([
            'bulan' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'user' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d) {
            $req = self::s($d['user'] ?? '');
            if ($req !== '') {
                $this->lingkup->assertCanSee($me, $req);
                $uid = $req;
            } else {
                // No filter always means the caller's own log, whatever
                // the lingkup: the screen is "my log", not the queue.
                $uid = self::s($me['id'] ?? '');
            }

            return $this->hadir->riwayat($uid, $d['bulan'], $this->lingkup->lingkup($me) !== 'sendiri');
        });
    }

    /** One punch's audit photo: self, HR, or the head of its division. */
    public function punchPhoto(Request $r, string $id)
    {
        $me = $this->me($r);
        $row = HrisKetukan::query()->find($id);
        if (! $row) {
            return ApiResponse::error('not_found', 'Ketukan tidak ada.', 404);
        }
        try {
            $scope = $this->lingkup->scopeUsers($me, null);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        if ($scope !== null && ! in_array($row->user_id, $scope, true)) {
            return ApiResponse::error('forbidden', 'Tidak berhak melihat foto ini.', 403);
        }
        $file = $this->hadir->punchPhotoPath($id);
        if ($file === null) {
            return ApiResponse::error('not_found', 'Foto tidak ada.', 404);
        }

        return response()->file($file, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }
}
