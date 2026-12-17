<?php

declare(strict_types=1);

namespace App\Modules\Bd\Http\V1;

use App\Modules\Bd\Models\BdTiket;
use App\Modules\Bd\Services\BdConflict;
use App\Modules\Bd\Services\BdTiketService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /api/v1/bd/tiket — Tiket Sistem (docs/api/bd.md "Tiket sistem"). */
class BdTiketController
{
    public function __construct(private readonly BdTiketService $tiket) {}

    public function index(Request $r): JsonResponse
    {
        $uid = self::uid($r);
        $rows = $this->tiket->list()->map(fn (BdTiket $t) => $this->row($uid, $t))->all();

        return ApiResponse::ok($rows, ['total' => count($rows), 'admin' => $this->tiket->isAdmin($uid)]);
    }

    public function store(Request $r): JsonResponse
    {
        $uid = self::uid($r);
        $t = $this->tiket->create($uid, $r->validate(self::rules(true)));

        return ApiResponse::created($this->row($uid, $t->refresh()));
    }

    /** Title, description, labels, attachments: the reporter while it is still Baru, or an admin. `status`: admins only. */
    public function update(Request $r, string $id): JsonResponse
    {
        $uid = self::uid($r);
        $f = $r->validate(self::rules(false) + ['status' => ['sometimes', Rule::in(BdTiket::STATUS)]]);

        return $this->write($r, $uid, $id, function (BdTiket $t) use ($uid, $f) {
            if (isset($f['status']) && ! $this->tiket->isAdmin($uid)) {
                return ApiResponse::error('forbidden', 'Hanya admin Task Management yang boleh mengubah status tiket.', 403);
            }
            if (! $this->tiket->mayEdit($uid, $t)) {
                return self::locked();
            }
            $lama = $t->files ?? [];
            $t->fill($f)->save();
            $this->tiket->dropFiles($lama, $t->files ?? []);

            return ApiResponse::ok($this->row($uid, $t));
        });
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        $uid = self::uid($r);

        return $this->write($r, $uid, $id, function (BdTiket $t) use ($uid) {
            if (! $this->tiket->mayEdit($uid, $t)) {
                return self::locked();
            }
            $t->delete();
            $this->tiket->dropFiles($t->files ?? []);

            return ApiResponse::ok(['deleted' => true]);
        });
    }

    private function write(Request $r, string $uid, string $id, \Closure $fn): JsonResponse
    {
        $v = trim((string) ($r->header('If-Match') ?: $r->query('version', '')), ' "W/');
        if (! ctype_digit($v)) {
            return ApiResponse::error('version_required', 'Send the version you edited as If-Match (or ?version=).', 428);
        }
        try {
            return $this->tiket->write($id, (int) $v, $fn)
                ?? ApiResponse::error('not_found', 'Tiket tidak ditemukan.', 404);
        } catch (BdConflict $e) {
            return ApiResponse::error('version_conflict', 'Tiket ini baru saja diubah orang lain. Muat ulang lalu ulangi.', 409,
                ['current' => $this->row($uid, $e->current['row'])]);
        }
    }

    private static function rules(bool $baru): array
    {
        return [
            'judul' => [$baru ? 'required' : 'sometimes', 'string', 'max:160'],
            'deskripsi' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'label' => ['sometimes', 'array', 'list'],
            'label.*' => ['string', 'distinct', Rule::in(BdTiket::LABEL)],
            'files' => ['sometimes', 'array', 'max:10'],
            'files.*' => ['array:key,name,mime,size'],
            'files.*.key' => ['required', 'string', 'regex:/^bdt_[a-f0-9]{16}\.[a-z0-9]{2,5}$/'],
            'files.*.name' => ['required', 'string', 'max:160'],
            'files.*.mime' => ['nullable', 'string', 'max:150'],
            'files.*.size' => ['nullable', 'integer', 'min:0'],
        ];
    }

    private function row(string $uid, BdTiket $t): array
    {
        return [
            'id' => $t->id,
            'judul' => $t->judul,
            'deskripsi' => (string) $t->deskripsi,
            'status' => $t->status,
            'label' => $t->label ?? [],
            'files' => $t->files ?? [],
            'pelaporId' => $t->pelapor_id,
            'pelaporNama' => $t->pelapor_nama,
            'bolehUbah' => $this->tiket->mayEdit($uid, $t),
            'version' => $t->version,
            'createdAt' => $t->created_at?->toIso8601String(),
            'updatedAt' => $t->updated_at?->toIso8601String(),
        ];
    }

    private static function uid(Request $r): string
    {
        return (string) $r->user()->getKey();
    }

    private static function locked(): JsonResponse
    {
        return ApiResponse::error('forbidden', 'Tiket hanya bisa diubah pelapornya selama masih Baru, atau oleh admin Task Management.', 403);
    }
}
