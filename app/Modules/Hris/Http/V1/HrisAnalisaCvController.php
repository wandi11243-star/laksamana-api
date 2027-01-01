<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Services\CvBerkas;
use App\Modules\Hris\Services\HrisCvAnalisa;
use App\Modules\Hris\Services\HrisCvAnalisaDaftar;
use App\Modules\Hris\Services\HrisCvArsip;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKelompokCalon;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisLingkup;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris — the "Analisa CV" page: HR picks CVs and open vacancies, and
 * the AI compares them on HR's press only. HR or superadmin only.
 */
final class HrisAnalisaCvController extends HrisBaseController
{
    private const ATURAN = [
        'lowongan_ids' => ['required', 'array', 'min:1', 'max:'.HrisCvAnalisa::MAKS_LOWONGAN],
        'lowongan_ids.*' => ['string', 'max:32'],
        'kandidat_setuju' => ['required', 'accepted'],
    ];

    private const PESAN = ['kandidat_setuju' => 'Pastikan kandidat setuju CV-nya dibaca AI, lalu centang persetujuannya.',
        'lowongan_ids' => 'Pilih 1 sampai '.HrisCvAnalisa::MAKS_LOWONGAN.' lowongan untuk dibandingkan.'];

    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisCvAnalisa $analisa,
        private readonly HrisCvAnalisaDaftar $daftar,
        private readonly HrisCvArsip $arsip,
        private readonly HrisLamaranService $calon,
    ) {
        parent::__construct($access);
    }

    /** Gate first, so crew get 403 rather than a validation error. */
    private function hr(Request $r): array
    {
        $me = $this->me($r);
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', 'Menganalisa CV hanya bisa dilakukan HR atau superadmin.', 403);
        }

        return $me;
    }

    public function index(Request $r): JsonResponse
    {
        try {
            $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['sumber' => ['nullable', 'in:'.implode(',', HrisCvAnalisaDaftar::SUMBER)],
            'lowongan' => ['nullable', 'string', 'max:32'], 'halaman' => ['nullable', 'integer', 'min:1'],
            'urut' => ['nullable', 'in:'.implode(',', HrisCvAnalisaDaftar::URUT)],
            'kelompok' => ['nullable', 'in:'.implode(',', HrisKelompokCalon::SEMUA)]]);
        try {
            [$data, $meta] = $this->daftar->daftar(self::s($d['sumber'] ?? 'BELUM'), self::s($d['lowongan'] ?? ''), (int) ($d['halaman'] ?? 1), self::s($d['urut'] ?? 'TERBARU'), self::s($d['kelompok'] ?? ''));

            return ApiResponse::ok($data, $meta);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** A CV that is not saved yet. */
    public function berkas(Request $r): JsonResponse
    {
        try {
            $me = $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(self::ATURAN + [
            'cv' => ['required', 'string', 'max:14500000'],
            'cv_nama' => ['required', 'string', 'max:180'],
            'nama' => ['nullable', 'string', 'max:120'],
        ], self::PESAN);

        return $this->run(fn () => $this->analisa->berkas($me, $this->analisa->lowongan($d['lowongan_ids']),
            CvBerkas::isi($d['cv']), $d['cv_nama'], self::s($d['nama'] ?? '')));
    }

    /** Archives the ticked applicants that fail a must-have requirement. */
    public function arsip(Request $r): JsonResponse
    {
        try {
            $me = $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['lamaran_ids' => ['required', 'array', 'min:1', 'max:50'], 'lamaran_ids.*' => ['string', 'max:32']],
            ['lamaran_ids' => 'Pilih 1 sampai 50 pelamar.']);

        return $this->run(fn () => $this->arsip->arsipkan($me, $d['lamaran_ids']));
    }

    private const CALON = ['calon' => ['required', 'array', 'min:1', 'max:50'], 'calon.*.lamaran_id' => ['required', 'string', 'max:32', 'distinct'],
        'calon.*.berubah' => ['required', 'integer', 'min:1']];

    /** Files the ticked applicants into the Pipeline. */
    public function pipeline(Request $r): JsonResponse
    {
        try {
            $me = $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(self::CALON + ['lowongan_id' => ['nullable', 'string', 'max:32']], ['calon' => 'Pilih 1 sampai 50 calon.']);

        return $this->run(fn () => $this->calon->keDaftarPipeline($me, $d['calon'], self::s($d['lowongan_id'] ?? '')));
    }

    /** Archives the ticked applicants from Daftar Calon. */
    public function arsipCalon(Request $r): JsonResponse
    {
        try {
            $me = $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(self::CALON, ['calon' => 'Pilih 1 sampai 50 calon.']);

        return $this->run(fn () => $this->calon->keArsip($me, $d['calon']));
    }

    /** The CV of a saved Lamaran. */
    public function lamaran(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(self::ATURAN, self::PESAN);

        return $this->run(function () use ($me, $id, $d) {
            $l = self::berCv($id);
            $this->analisa->lamaran($me, $l, $this->analisa->lowongan($d['lowongan_ids']));

            return $this->daftar->satu($l);
        });
    }

    /** Only the bot: a score HR typed in by hand would pass for an AI reading. */
    private function agen(Request $r): array
    {
        $me = $this->me($r);
        if (! $this->lingkup->isAgenAktif($me)) {
            throw new HrisError('forbidden', 'Hanya akun agen rekrutmen yang mengirim hasil analisa.', 403);
        }

        return $me;
    }

    private static function berCv(string $id): HrisLamaran
    {
        return HrisLamaran::query()->whereNotNull('cv_path')->find($id)
            ?? throw new HrisError('not_found', 'Lamaran dengan CV ini tidak ada.', 404);
    }

    /** What the agent reads with its own AI. */
    public function bahan(Request $r, string $id): JsonResponse
    {
        try {
            $this->agen($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['lowongan_ids' => ['nullable', 'array', 'max:'.HrisCvAnalisa::MAKS_LOWONGAN], 'lowongan_ids.*' => ['string', 'max:32']]);

        return $this->run(fn () => $this->analisa->bahanAgen(self::berCv($id), $d['lowongan_ids'] ?? []));
    }

    /** The agent's own reading of a saved Lamaran. */
    public function hasil(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->agen($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $daftar = ['nullable', 'array', 'max:5'];
        $d = $r->validate([
            'sidik' => ['required', 'string', 'size:64'],
            'model' => ['nullable', 'string', 'max:60'],
            'lowongan' => ['required', 'array', 'min:1', 'max:'.HrisCvAnalisa::MAKS_LOWONGAN],
            'lowongan.*.lowongan_id' => ['required', 'string', 'max:32', 'distinct'],
            'lowongan.*.sidik' => ['required', 'string', 'size:64'],
            'lowongan.*.kriteria' => ['required', 'array', 'min:1', 'max:20'],
            'lowongan.*.kriteria.*.no' => ['required', 'integer', 'min:1'],
            'lowongan.*.kriteria.*.status' => ['required', 'in:TERPENUHI,SEBAGIAN,TIDAK_TERLIHAT,BERTENTANGAN'],
            'lowongan.*.kriteria.*.kutipan' => ['nullable', 'string', 'max:300'],
            'lowongan.*.kriteria.*.alasan' => ['nullable', 'string', 'max:300'],
            'ringkasan' => ['nullable', 'string', 'max:800'],
            'kekuatan' => $daftar, 'kekuatan.*' => ['string', 'max:300'],
            'perlu_digali' => $daftar, 'perlu_digali.*' => ['string', 'max:300'],
            'pertanyaan' => $daftar, 'pertanyaan.*' => ['string', 'max:300'],
        ]);

        return $this->run(function () use ($me, $id, $d) {
            $l = self::berCv($id);
            $this->analisa->hasilAgen($me, $l, $d);

            return $this->daftar->satu($l);
        });
    }
}
