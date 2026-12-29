<?php

namespace App\Modules\Dw\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Dw\Services\DwConflict;
use App\Modules\Dw\Services\DwGuests;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisDwKehadiranService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisIzinAbsen;
use App\Support\Api\ApiResponse;
use App\Support\JsonDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * /api/v1/dw — Daily Worker for new apps. Same rules as the legacy compat
 * route (DwService); the caller is the Sanctum user behind `module:dw`.
 *
 * Covers every screen of the DW Panel (NAV_DEF in deploy/dw/index.html):
 * overview & schedule reads (Dashboard, Kalender), the talent pool
 * (Database DW), head requests incl. assigning (Permintaan, Antrean),
 * assignments incl. decisions (Antrean, Kalender), attendance + replacement
 * (Konfirmasi Kehadiran), payment ticks (Pembayaran), settings (Pengaturan)
 * and the admin wipe. Rekap Pegawai and the money math are computed
 * client-side from these same reads (the module stores no tariffs in PHP);
 * Kalender Tamu reads `GET /guests` (daily pax per source, served in-process
 * from the marketing/event/reservasi modules so a `dw` holder needs none of
 * them); Hak Akses reads hr/akses from settings plus the account roster.
 *
 * Rule violations surface as 403 `forbidden` with the legacy message; an
 * overlap that the legacy API answers with {saved:false} is a 409 `overlap`
 * here with the conflict in error.details; replacement clashes the legacy
 * API throws as errors stay 422 `rejected` with the legacy message.
 */
class DwController
{
    public function __construct(
        private readonly DwService $dw,
        private readonly DwGuests $guests,
        private readonly OfficeAccess $access,
        private readonly HrisDwAkunService $akun,
        private readonly HrisDwKehadiranService $absen,
    ) {}

    /** whoami-shaped identity for the service rules. */
    private function me(Request $r): array
    {
        return $this->access->profile($this->access->userById((string) $r->user()->getKey()));
    }

    /** Service rule exceptions -> v1 errors. */
    private function run(callable $fn, int $okStatus = 200): JsonResponse
    {
        try {
            $out = $fn();
            if (is_array($out) && array_key_exists('saved', $out) && $out['saved'] === false) {
                return ApiResponse::error('overlap', 'Shift bertindih dengan jadwal yang sudah ada.', 409, $out);
            }

            return ApiResponse::ok($out, [], $okStatus);
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'tidak_berhak:')) {
                return ApiResponse::error('forbidden', trim(substr($msg, 13)), 403);
            }

            return ApiResponse::error('rejected', $msg, 422);
        }
    }

    // ------------------------------------------------------------ reads

    /** One-call bootstrap: setting, talent pool, assignments, requests + roles (same as legacy getAll). */
    public function overview(Request $r): JsonResponse
    {
        $d = $r->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $me = $this->me($r);
        // v1 defaults to the current month (WIB); legacy getAll stays
        // unbounded when the bounds are absent (byte-compatible).
        $hariIni = gmdate('Y-m-d', time() + 7 * 3600);
        $from = $d['from'] ?? substr($hariIni, 0, 7).'-01';
        $to = $d['to'] ?? $hariIni;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $data = $this->dw->readAll($from, $to, $this->dw->bolehLihat($me));
        $data['peran'] = $this->dw->peran($me);
        $data['peran']['ubahAbsen'] = $data['peran']['hrd'] === 1 || app(HrisIzinAbsen::class)->punya($me['id'] ?? '') ? 1 : 0;
        $data['pekerja'] = $this->denganAkun($data['pekerja'], $me);
        // v1 only: hadir_sumber + absen per assignment (HRIS DW punching), one punch query.
        $data['ajuan'] = $this->absen->perkaya($data['ajuan']);

        return ApiResponse::ok($data, ['from' => $from, 'to' => $to]);
    }

    /** Approved shifts in a range (= legacy jadwalDW): {rows, dari, sampai}. */
    public function schedule(Request $r): JsonResponse
    {
        $d = $r->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d']]);

        return $this->run(fn () => $this->dw->scheduleRange($d['from'], $d['to']));
    }

    /** Daily guest pax per source in a range (Kalender Tamu): {rows[{tgl, sumber, pax}], dari, sampai}. */
    public function guests(Request $r): JsonResponse
    {
        $d = $r->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d']]);

        return $this->run(fn () => $this->guests->range($d['from'], $d['to']));
    }

    // ------------------------------------------------------------ workers

    public function workers(Request $r): JsonResponse
    {
        $d = $r->validate([
            'status' => ['nullable', 'string', 'max:16'],
            'divisi' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:100'],
        ] + HrisHalaman::ATURAN);
        $me = $this->me($r);

        $rows = $this->dw->listWorkers($d, $this->dw->bolehLihat($me));
        if (HrisHalaman::diminta($d)) {
            $hal = HrisHalaman::potong($rows, $d);

            return ApiResponse::ok($this->denganAkun($hal['data'], $me), $hal['meta']);
        }

        return ApiResponse::ok($this->denganAkun($rows, $me));
    }

    /**
     * #427: HRD sees whether each worker has a HRIS login (`akun`: ada +
     * status BELUM_ADA|AKTIF|NONAKTIF). Others get the rows untouched.
     *
     * @param  array<int,array<string,mixed>>  $rows
     * @return array<int,array<string,mixed>>
     */
    private function denganAkun(array $rows, array $me): array
    {
        if (! $this->dw->isHrd($me)) {
            return $rows;
        }
        $ringkas = $this->akun->ringkasan();
        foreach ($rows as &$p) {
            $p['akun'] = $ringkas[(string) $p['id']] ?? ['ada' => false, 'status' => 'BELUM_ADA'];
        }

        return $rows;
    }

    public function worker(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $all = $this->denganAkun($this->dw->listWorkers([], $this->dw->bolehLihat($me)), $me);
        foreach ($all as $p) {
            if ((string) $p['id'] === $id) {
                return ApiResponse::ok($p);
            }
        }

        return ApiResponse::error('not_found', 'Worker not found.', 404);
    }

    public function createWorker(Request $r): JsonResponse
    {
        $row = $this->workerRow($r);
        unset($row['id']); // creates always mint a new id
        $me = $this->me($r);

        return $this->run(function () use ($row, $me) {
            $this->dw->assertHrd($me, 'Mengubah data daily worker');
            $out = $this->dw->savePekerja($row, $me['name']);
            // #427: the new worker gets a HRIS login in the same request; the PIN is shown once.
            // The worker is already saved, so a failure here is reported next to it, not thrown.
            try {
                $out['akun'] = $this->akun->buatBilaBelumAda((string) $out['id'], (string) $me['name']);
            } catch (\Throwable $e) {
                report($e);
                $out['akun'] = null;
                $out['akun_galat'] = $e instanceof HrisError ? $e->getMessage() : 'Akun belum bisa dibuat. Coba lagi dari profil DW.';
            }

            return $out;
        }, 201);
    }

    public function saveWorker(Request $r, string $id): JsonResponse
    {
        $row = $this->workerRow($r);
        $row['id'] = $id;
        $me = $this->me($r);
        if (! $this->dw->pekerjaById($id)) {
            return ApiResponse::error('not_found', 'Worker not found.', 404);
        }

        return $this->run(function () use ($row, $me) {
            $this->dw->assertHrd($me, 'Mengubah data daily worker');

            return $this->dw->savePekerja($row, $me['name']);
        });
    }

    public function deleteWorker(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        if (! $this->dw->pekerjaById($id)) {
            return ApiResponse::error('not_found', 'Worker not found.', 404);
        }

        return $this->run(function () use ($me, $id) {
            $this->dw->assertHrd($me, 'Menghapus daily worker');

            return $this->dw->deletePekerja($id);
        });
    }

    private function workerRow(Request $r): array
    {
        return $r->validate([
            'id' => ['nullable', 'string', 'max:32'],
            'nama' => ['nullable', 'string', 'max:120'],
            'hp' => ['nullable', 'string', 'max:32'],
            'gender' => ['nullable', 'string', 'max:10'],
            'area' => ['nullable', 'string', 'max:80'],
            'bank' => ['nullable', 'string', 'max:120'],
            'bayarJenis' => ['nullable', 'string', 'max:16'],
            'bayarBank' => ['nullable', 'string', 'max:60'],
            'bayarNomor' => ['nullable', 'string', 'max:60'],
            'bayarNama' => ['nullable', 'string', 'max:120'],
            'divisi' => ['nullable'],
            'posisi' => ['nullable'],
            'skill' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:16'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);
    }

    // ------------------------------------------------------------ requests

    public function requests(Request $r): JsonResponse
    {
        $d = $r->validate([
            'divisi' => ['nullable', 'string', 'max:16'],
            'status' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ] + HrisHalaman::ATURAN);
        $f = [];
        if (! empty($d['divisi'])) {
            $f['divisi'] = $d['divisi'];
        }
        if (! empty($d['status'])) {
            $f['status'] = explode(',', (string) $d['status']);
        }
        if (! empty($d['from'])) {
            $f['dari'] = $d['from'];
        }
        if (! empty($d['to'])) {
            $f['sampai'] = $d['to'];
        }

        $rows = $this->dw->listRequests($f);
        if (! HrisHalaman::diminta($d)) {
            return ApiResponse::ok($rows);
        }
        // A page is for the screen: heads get their own divisions, soonest first.
        $rows = $this->milikDivisi($rows, $this->me($r));
        usort($rows, fn ($a, $b) => [$a['tgl'], $a['m']] <=> [$b['tgl'], $b['m']]);
        $hal = HrisHalaman::potong($rows, $d);

        return ApiResponse::ok($hal['data'], $hal['meta']);
    }

    public function request(string $id): JsonResponse
    {
        $pm = $this->dw->permintaanById($id);

        return $pm ? ApiResponse::ok($this->dw->bentukPermintaan($pm))
            : ApiResponse::error('not_found', 'Request not found.', 404);
    }

    public function createRequest(Request $r): JsonResponse
    {
        $row = $this->requestRow($r);
        unset($row['id']);
        $me = $this->me($r);

        return $this->run(function () use ($row, $me) {
            $div = isset($row['divisi']) && ! is_array($row['divisi']) ? mb_substr(trim((string) $row['divisi']), 0, 16) : '';
            $this->dw->assertMinta($me, $div);

            return $this->dw->savePermintaan($row, $me['name']);
        }, 201);
    }

    public function saveRequest(Request $r, string $id): JsonResponse
    {
        $row = $this->requestRow($r);
        $row['id'] = $id;
        $me = $this->me($r);
        if (! $this->dw->permintaanById($id)) {
            return ApiResponse::error('not_found', 'Request not found.', 404);
        }

        return $this->run(function () use ($row, $me) {
            $div = isset($row['divisi']) && ! is_array($row['divisi']) ? mb_substr(trim((string) $row['divisi']), 0, 16) : '';
            $this->dw->assertMinta($me, $div);

            return $this->dw->savePermintaan($row, $me['name']);
        });
    }

    public function decideRequest(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['status' => ['required', 'in:DISETUJUI,DITOLAK,MENUNGGU,BATAL'], 'nota' => ['nullable', 'string', 'max:255']]);
        $me = $this->me($r);
        $pm = $this->dw->permintaanById($id);
        if (! $pm) {
            return ApiResponse::error('not_found', 'Request not found.', 404);
        }

        return $this->run(function () use ($me, $pm, $id, $d) {
            if (! $this->dw->isHrd($me)) {
                $h = (isset($me['headDivisi']) && is_array($me['headDivisi'])) ? $me['headDivisi'] : [];
                if ($d['status'] !== 'BATAL' || ! in_array($pm['divisi'], $h, true)) {
                    throw new RuntimeException('tidak_berhak: Menyetujui atau menolak permintaan hanya bisa dilakukan HRD.');
                }
            }

            return $this->dw->decidePermintaan($id, $d['status'], $d['nota'] ?? '', $me['name']);
        });
    }

    public function assign(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['dwIds' => ['required', 'array', 'min:1'], 'dwIds.*' => ['string', 'max:32']]);
        $me = $this->me($r);
        if (! $this->dw->permintaanById($id)) {
            return ApiResponse::error('not_found', 'Request not found.', 404);
        }

        return $this->run(function () use ($me, $id, $d) {
            $this->dw->assertHrd($me, 'Menugaskan daily worker');

            return $this->dw->assignDw($id, $d['dwIds'], $me['name']);
        });
    }

    public function deleteRequest(Request $r, string $id): JsonResponse
    {
        $pm = $this->dw->permintaanById($id);
        if (! $pm) {
            return ApiResponse::error('not_found', 'Request not found.', 404);
        }
        $me = $this->me($r);

        return $this->run(function () use ($me, $pm, $id) {
            if (! $this->dw->isHrd($me)) {
                $h = (isset($me['headDivisi']) && is_array($me['headDivisi'])) ? $me['headDivisi'] : [];
                if (! in_array($pm['divisi'], $h, true)) {
                    throw new RuntimeException('tidak_berhak: Permintaan ini bukan milik divisi Anda.');
                }
            }

            return $this->dw->deletePermintaan($id);
        });
    }

    private function requestRow(Request $r): array
    {
        return $r->validate([
            'id' => ['nullable', 'string', 'max:32'],
            'divisi' => ['nullable', 'string', 'max:16'],
            'tgl' => ['nullable', 'date_format:Y-m-d'],
            'm' => ['nullable', 'string', 'max:5'],
            's' => ['nullable', 'string', 'max:5'],
            'posisi' => ['nullable', 'string', 'max:60'],
            'jumlah' => ['nullable', 'integer', 'min:1', 'max:30'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'usulan' => ['nullable', 'array', 'max:30'],
            'usulan.*' => ['string', 'max:32'],
        ]);
    }

    // ------------------------------------------------------------ assignments

    /**
     * @param  array<int,array<string,mixed>>  $rows
     * @return array<int,array<string,mixed>>
     */
    private function milikDivisi(array $rows, array $me): array
    {
        $peran = $this->dw->peran($me);
        if ($peran['hrd'] === 1 || $peran['admin'] === 1) {
            return $rows;
        }

        return array_values(array_filter($rows, fn ($x) => in_array($x['divisi'], $peran['divisi'], true)));
    }

    public function assignments(Request $r): JsonResponse
    {
        $d = $r->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'chip' => ['nullable', 'in:MENUNGGU,DISETUJUI,HADIR,ALFA'],
            'tgl' => ['nullable', 'date_format:Y-m-d'],
            'dwId' => ['nullable', 'string', 'max:32'],
            'divisi' => ['nullable', 'string', 'max:16'],
            'status' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ] + HrisHalaman::ATURAN);
        $f = [];
        foreach (['dwId' => 'dwId', 'divisi' => 'divisi'] as $in => $k) {
            if (! empty($d[$in])) {
                $f[$k] = $d[$in];
            }
        }
        if (! empty($d['status'])) {
            $f['status'] = explode(',', (string) $d['status']);
        }
        if (! empty($d['from'])) {
            $f['dari'] = $d['from'];
        }
        if (! empty($d['to'])) {
            $f['sampai'] = $d['to'];
        }

        if (! HrisHalaman::diminta($d)) {
            return ApiResponse::ok($this->absen->perkaya($this->dw->listAssignments($f)));
        }
        $rows = $this->milikDivisi($this->dw->listAssignments($f), $this->me($r));
        // One day only: the date range above also lets every waiting row through.
        if (! empty($d['tgl'])) {
            $rows = array_values(array_filter($rows, fn ($x) => $x['tgl'] === $d['tgl']));
        }
        $chip = (string) ($d['chip'] ?? '');
        if ($chip !== '') {
            $rows = array_values(array_filter($rows, fn ($x) => match ($chip) {
                'MENUNGGU', 'DISETUJUI' => $x['status'] === $chip,
                'HADIR' => $x['status'] === 'DISETUJUI' && in_array($x['hadir'], ['HADIR', 'TELAT'], true),
                default => $x['status'] === 'DISETUJUI' && $x['hadir'] === 'ALFA',
            }));
        }
        $q = mb_strtolower(trim((string) ($d['q'] ?? '')));
        if ($q !== '') {
            $nama = [];
            foreach ($this->dw->listWorkers([], false) as $p) {
                $nama[(string) $p['id']] = mb_strtolower((string) $p['nama']);
            }
            $rows = array_values(array_filter($rows, fn ($x) => str_contains($nama[(string) $x['dwId']] ?? '', $q)));
        }
        $hal = HrisHalaman::potong($rows, $d);

        return ApiResponse::ok($hal['data'], $hal['meta']);
    }

    public function assignment(string $id): JsonResponse
    {
        $a = $this->dw->ajuanById($id);

        return $a ? ApiResponse::ok($this->absen->perkaya([$this->dw->bentukAjuan($a)])[0])
            : ApiResponse::error('not_found', 'Assignment not found.', 404);
    }

    /**
     * Creates (or re-submits, when `id` names an existing row — an edit
     * always returns it to MENUNGGU for re-approval). `timpa: true` replaces
     * the conflicting shift after the caller shows the conflict. An overlap
     * without `timpa` is a 409 `overlap`.
     */
    public function createAssignment(Request $r): JsonResponse
    {
        $row = $this->assignmentRow($r);
        $me = $this->me($r);

        return $this->run(function () use ($row, $me) {
            $div = isset($row['divisi']) && ! is_array($row['divisi']) ? mb_substr(trim((string) $row['divisi']), 0, 16) : '';
            $this->dw->assertMinta($me, $div);

            return $this->dw->saveAjuan($row, $me['name']);
        }, 201);
    }

    public function decideAssignment(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['status' => ['required', 'in:DISETUJUI,DITOLAK,MENUNGGU,BATAL'], 'nota' => ['nullable', 'string', 'max:255']]);
        $me = $this->me($r);
        if (! $this->dw->ajuanById($id)) {
            return ApiResponse::error('not_found', 'Assignment not found.', 404);
        }

        return $this->run(function () use ($me, $id, $d) {
            $this->dw->assertHrd($me, 'Memutuskan ajuan daily worker');

            return $this->dw->decideAjuan($id, $d['status'], $d['nota'] ?? '', $me['name']);
        });
    }

    public function decideMany(Request $r): JsonResponse
    {
        $d = $r->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['string', 'max:32'],
            'status' => ['required', 'in:DISETUJUI,DITOLAK,MENUNGGU,BATAL'],
            'nota' => ['nullable', 'string', 'max:255'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d) {
            $this->dw->assertHrd($me, 'Memutuskan ajuan daily worker');

            return $this->dw->decideBanyak($d['ids'], $d['status'], $d['nota'] ?? '', $me['name']);
        });
    }

    public function deleteAssignment(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        if (! $this->dw->ajuanById($id)) {
            return ApiResponse::error('not_found', 'Assignment not found.', 404);
        }

        return $this->run(function () use ($me, $id) {
            $this->dw->assertHrd($me, 'Menghapus ajuan');

            return $this->dw->deleteAjuan($id);
        });
    }

    // ------------------------------------------------------------ attendance

    /**
     * Konfirmasi Kehadiran: marks who really came ('' resets to unconfirmed;
     * ALFA is unpaid, ''/HADIR/TELAT are paid — the pay screens read the same
     * flag). HRD, or the head of the ROW's division (whoever was on site).
     */
    public function attendance(Request $r, string $id): JsonResponse
    {
        $d = $r->validate([
            'hadir' => ['nullable', 'string', 'max:10'],
            'nota' => ['nullable', 'string', 'max:255'],
        ]);
        $a = $this->dw->ajuanById($id);
        if (! $a) {
            return ApiResponse::error('not_found', 'Assignment not found.', 404);
        }
        $me = $this->me($r);

        return $this->run(function () use ($me, $a, $id, $d) {
            if (! app(HrisIzinAbsen::class)->punya($me['id'] ?? '')) {
                $this->dw->assertMinta($me, (string) $a['divisi']);
            }

            return $this->dw->saveHadir($id, $d['hadir'] ?? '', $d['nota'] ?? '', $me['name']);
        });
    }

    /**
     * Replacement on location: the old row turns ALFA ("Digantikan <name>")
     * and the replacement is born as its own DISETUJUI + HADIR row carrying
     * the same permintaan_id. Same gate as attendance. A clash with the
     * replacement's own hours is 422 `rejected` with the legacy message.
     */
    public function replace(Request $r, string $id): JsonResponse
    {
        $d = $r->validate([
            'dwBaru' => ['required', 'string', 'max:32'],
            'nota' => ['nullable', 'string', 'max:255'],
        ]);
        $a = $this->dw->ajuanById($id);
        if (! $a) {
            return ApiResponse::error('not_found', 'Assignment not found.', 404);
        }
        $me = $this->me($r);

        return $this->run(function () use ($me, $a, $id, $d) {
            $this->dw->assertMinta($me, (string) $a['divisi']);

            return $this->dw->gantiOrang($id, $d['dwBaru'], $d['nota'] ?? '', $me['name']);
        });
    }

    // ------------------------------------------------------------ settings

    /**
     * Pengaturan + Hak Akses (read): the whole setting blob — tariffs,
     * default hours, position maps, quotas, hr list, access matrix and the
     * payment ticks. Same visibility as /overview (any module holder reads;
     * the screens decide what to show from peran).
     */
    public function settings(): JsonResponse
    {
        $v = $this->dw->settingVersion();

        return ApiResponse::ok($this->dw->setting(), ['version' => $v], 200, ['ETag' => '"'.$v.'"']);
    }

    /**
     * Pengaturan (write): the request body IS the setting blob. HRD sets
     * tariffs, quotas, default hours and position maps. The hr list and the
     * akses matrix are kept from the stored value unless the caller is a
     * module admin — silently keeping them, exactly like the legacy route.
     * `bayarLunas` is always kept (ticks go through POST /payments/marks).
     * The version (GET meta.version = updated_at) is REQUIRED as If-Match or
     * ?version= (428 without, 409 when stale), checked under the row lock (#303).
     */
    public function saveSettings(Request $r): JsonResponse
    {
        $h = $r->header('If-Match');
        $base = is_string($h) && $h !== '' ? trim($h, ' "W/') : $r->query('version');
        if (! is_string($base) || ! ctype_digit($base)) {
            return ApiResponse::error('version_required', 'Send the version you edited as If-Match (or ?version=).', 428);
        }
        // decoded keeping {} as objects: the blob's maps must not come back as []
        $data = JsonDoc::decode($r->getContent());
        $me = $this->me($r);

        try {
            return $this->run(function () use ($data, $me, $base) {
                $this->dw->assertHrd($me, 'Mengubah pengaturan modul');

                return $this->dw->saveSettingVersioned($data, $me['name'], DwService::isAdmin($me), (int) $base);
            });
        } catch (DwConflict $e) {
            return ApiResponse::error('version_conflict', 'The settings were saved by someone else. Reload and apply your change again.', 409, ['version' => $e->current]);
        }
    }

    // ------------------------------------------------------------ payments

    /**
     * Pembayaran: ticks one transfer row done (or unticks it). HRD only;
     * heads see the ticks but their button renders dead. Read the ticks from
     * GET /settings (`bayarLunas{"senin|kunci":{at,oleh}}`); the money math
     * itself stays client-side (no tariffs in PHP).
     */
    public function markPaid(Request $r): JsonResponse
    {
        $d = $r->validate([
            'senin' => ['required', 'date_format:Y-m-d'],
            'kunci' => ['required', 'string', 'max:120'],
            'nyala' => ['nullable', 'boolean'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d) {
            $this->dw->assertHrd($me, 'Menandai pembayaran');

            return $this->dw->tandaiBayar($d['senin'], $d['kunci'], ! empty($d['nyala']), $me['name']);
        });
    }

    // ------------------------------------------------------------ admin

    /**
     * Pengaturan (danger zone): empties every head request and assignment
     * (the talent pool only with pekerja:true). Module admin only, plus the
     * typed 'HAPUS SEMUA' confirmation — same double guard as legacy.
     */
    public function clearAll(Request $r): JsonResponse
    {
        $d = $r->validate([
            'konfirmasi' => ['nullable', 'string', 'max:32'],
            'pekerja' => ['nullable', 'boolean'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d) {
            if (trim((string) ($d['konfirmasi'] ?? '')) !== 'HAPUS SEMUA') {
                throw new RuntimeException('Konfirmasi tidak cocok — pengosongan dibatalkan.');
            }

            return $this->dw->kosongkanSemua(! empty($d['pekerja']), $me['name']);
        });
    }

    private function assignmentRow(Request $r): array
    {
        return $r->validate([
            'id' => ['nullable', 'string', 'max:32'],
            'dwId' => ['nullable', 'string', 'max:32'],
            'tgl' => ['nullable', 'date_format:Y-m-d'],
            'm' => ['nullable', 'string', 'max:5'],
            's' => ['nullable', 'string', 'max:5'],
            'divisi' => ['nullable', 'string', 'max:16'],
            'posisi' => ['nullable', 'string', 'max:60'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'timpa' => ['nullable', 'boolean'],
        ]);
    }
}
