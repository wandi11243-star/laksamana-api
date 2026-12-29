<?php

declare(strict_types=1);

namespace App\Modules\Promo\Http\V1;

use App\Modules\Promo\Services\PromoAccess;
use App\Modules\Promo\Services\PromoAtur;
use App\Modules\Promo\Services\PromoKasir;
use App\Modules\Promo\Services\PromoPrograms;
use App\Modules\Promo\Services\PromoView;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/promo (docs/api/promo.md). Every rule lives in the services. */
final class PromoController
{
    public function __construct(
        private readonly PromoAccess $access,
        private readonly PromoView $view,
        private readonly PromoPrograms $programs,
        private readonly PromoKasir $kasir,
        private readonly PromoAtur $atur,
    ) {}

    private function saya(Request $r): array
    {
        return $this->access->saya((string) $r->user()->getKey());
    }

    /** The `If-Match` version of a write, null when the client sent none. */
    private function versi(Request $r): ?int
    {
        $v = trim((string) $r->header('If-Match'), ' "W/');

        return ctype_digit($v) ? (int) $v : null;
    }

    private function text(Request $r, string $k): string
    {
        $v = $r->input($k);

        return is_scalar($v) ? (string) $v : '';
    }

    /** The body's plain values: a list or object where a word belongs is dropped, not an error. */
    private function isian(Request $r): array
    {
        return array_filter($r->all(), 'is_scalar');
    }

    // ── reads ──

    public function state(Request $r): JsonResponse
    {
        return ApiResponse::ok($this->view->state($this->saya($r)));
    }

    public function show(Request $r, string $id): JsonResponse
    {
        return ApiResponse::ok($this->view->program($id, $this->saya($r)));
    }

    public function pemakaian(Request $r): JsonResponse
    {
        $q = $r->validate(['dari' => 'required|date_format:Y-m-d', 'sampai' => 'required|date_format:Y-m-d']);

        return ApiResponse::ok($this->view->laporan($q['dari'], $q['sampai'], $this->saya($r)));
    }

    public function tamu(): JsonResponse
    {
        return ApiResponse::ok($this->view->tamu());
    }

    public function klien(Request $r): JsonResponse
    {
        PromoAccess::wajib($this->saya($r), 'cek');

        return ApiResponse::ok($this->view->klien($this->text($r, 'hp')));
    }

    public function riwayatKlien(Request $r): JsonResponse
    {
        // a phone number's history: Marketing (Database Klien) or the roles that handle guests and reports
        $saya = $this->saya($r);
        if (! $this->access->bolehMarketing($saya['key'])) {
            PromoAccess::wajib($saya, 'cek', 'laporan');
        }

        return ApiResponse::ok($this->view->riwayatKlien($this->text($r, 'hp')));
    }

    // ── programs ──

    public function store(Request $r): JsonResponse
    {
        [$id, $hasil] = $this->programs->simpan(null, (array) $r->input('program'), $r->boolean('draft'), $this->saya($r), null);

        return ApiResponse::created(['id' => $id, 'hasil' => $hasil]);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        [$id, $hasil] = $this->programs->simpan($id, (array) $r->input('program'), $r->boolean('draft'), $this->saya($r), $this->versi($r));

        return ApiResponse::ok(['id' => $id, 'hasil' => $hasil]);
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        $this->programs->hapus($id, $this->saya($r), $this->versi($r));

        return ApiResponse::ok(['deleted' => true]);
    }

    public function status(Request $r, string $id): JsonResponse
    {
        $this->programs->status($id, $this->text($r, 'aksi'), $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function setuju(Request $r, string $id): JsonResponse
    {
        return ApiResponse::ok(['hasil' => $this->programs->setuju($id, $this->saya($r), $this->versi($r))]);
    }

    public function kembalikan(Request $r, string $id): JsonResponse
    {
        $this->programs->kembalikan($id, $this->text($r, 'alasan'), $this->saya($r), $this->versi($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function baca(Request $r, string $id): JsonResponse
    {
        $this->programs->baca($id, $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function imbalan(Request $r, string $id, string $imbalan): JsonResponse
    {
        $this->programs->imbalan($id, $imbalan, $r->boolean('ok'), $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function bagikan(Request $r, string $id): JsonResponse
    {
        $this->programs->bagikan($id, (int) $r->input('jumlah'), $this->text($r, 'nama'), $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function voucher(Request $r, string $id): JsonResponse
    {
        $this->programs->voucher($id, $this->text($r, 'aksi'), $this->text($r, 'nama'), $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    // ── counter ──

    public function cek(Request $r): JsonResponse
    {
        return ApiResponse::ok($this->kasir->cek($this->isian($r), $this->saya($r)));
    }

    public function pakai(Request $r): JsonResponse
    {
        return ApiResponse::created($this->kasir->pakai($this->isian($r), $this->saya($r)));
    }

    public function batal(Request $r, string $id): JsonResponse
    {
        $this->kasir->batal($id, $this->text($r, 'alasan'), $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    // ── settings ──

    public function pengaturan(Request $r): JsonResponse
    {
        $this->atur->pengaturan($this->isian($r), $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function akun(Request $r): JsonResponse
    {
        return ApiResponse::ok($this->atur->akun($this->saya($r)));
    }

    public function anggota(Request $r, string $key): JsonResponse
    {
        $this->atur->anggota($key, $this->isian($r) + ['div' => (array) $r->input('div')], $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function hapusAnggota(Request $r, string $key): JsonResponse
    {
        $this->atur->hapusAnggota($key, $this->saya($r));

        return ApiResponse::ok(['ok' => true]);
    }

    public function mitraBaru(Request $r): JsonResponse
    {
        return ApiResponse::created(['id' => $this->atur->mitra(null, $this->isian($r), $this->saya($r))]);
    }

    public function mitraUbah(Request $r, string $id): JsonResponse
    {
        return ApiResponse::ok(['id' => $this->atur->mitra($id, $this->isian($r), $this->saya($r))]);
    }

    public function hari(Request $r): JsonResponse
    {
        $this->atur->hari($this->isian($r), $this->saya($r));

        return ApiResponse::created(['ok' => true]);
    }
}
