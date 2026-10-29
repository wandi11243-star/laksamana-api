<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisIzinPolicy;
use App\Modules\Hris\Models\HrisIzinTahap;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisPolicyResolver;
use App\Modules\Hris\Services\HrisRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/izin-policy — manage the per-division leave policy and
 * preview the frozen chain a request would walk. Reads and preview are
 * crew surface; replacing the policy needs an HRIS module admin.
 */
final class HrisPolicyController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisPolicyResolver $kebijakan,
    ) {
        parent::__construct($access);
    }

    /** Every policy with its ordered steps. */
    public function index(): JsonResponse
    {
        return $this->run(function (): array {
            $out = [];
            foreach (HrisIzinPolicy::query()->orderBy('jenis')->orderBy('divisi_id')->get() as $p) {
                $out[] = $this->ringkas($p);
            }

            return $out;
        });
    }

    /**
     * Replace the whole policy set in one call. Running requests keep
     * their snapshot; only requests filed afterwards walk the new chain.
     */
    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'policies' => ['required', 'array', 'max:100'],
            'policies.*.divisi_id' => ['nullable', 'string', 'max:64'],
            'policies.*.jenis' => ['required', 'string', 'max:8'],
            'policies.*.nama' => ['nullable', 'string', 'max:120'],
            'policies.*.aktif' => ['nullable', 'boolean'],
            'policies.*.prioritas' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'policies.*.tahapan' => ['required', 'array', 'min:1', 'max:10'],
            'policies.*.tahapan.*.peran' => ['required', 'string', 'max:24'],
            'policies.*.tahapan.*.aturan' => ['nullable', 'string', 'max:24'],
            'policies.*.tahapan.*.min_hari' => ['nullable', 'integer', 'min:1', 'max:31'],
            'policies.*.tahapan.*.orang_user_id' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $d): array {
            $uid = self::s($me['id'] ?? '');
            if ($uid === '' || ! $this->access->isModuleAdmin($uid, 'hris')) {
                throw new HrisError('forbidden', 'Kelola aturan izin hanya bisa dilakukan HR/admin modul HRIS.', 403);
            }
            // Validate the full payload before touching any row.
            foreach ($d['policies'] as $p) {
                HrisRequestService::assertJenis(self::s($p['jenis'] ?? ''));
                foreach ($p['tahapan'] as $t) {
                    if (! in_array($t['peran'], HrisIzinPolicy::PERAN, true)) {
                        throw new HrisError('validation_failed',
                            'Peran tahap harus salah satu: '.implode(', ', HrisIzinPolicy::PERAN).'.', 422);
                    }
                    $aturan = self::s($t['aturan'] ?? 'SATU_CUKUP') ?: 'SATU_CUKUP';
                    if (! in_array($aturan, HrisIzinPolicy::ATURAN, true)) {
                        throw new HrisError('validation_failed',
                            'Aturan tahap harus salah satu: '.implode(', ', HrisIzinPolicy::ATURAN).'.', 422);
                    }
                }
            }
            $keluar = HrisIzinPolicy::query()->getConnection()->transaction(function () use ($d): array {
                HrisIzinTahap::query()->delete();
                HrisIzinPolicy::query()->delete();
                $out = [];
                foreach ($d['policies'] as $p) {
                    $row = HrisIzinPolicy::query()->create([
                        'divisi_id' => self::s($p['divisi_id'] ?? '') === '' ? null : self::s($p['divisi_id']),
                        'jenis' => HrisRequestService::assertJenis(self::s($p['jenis'] ?? '')),
                        'nama' => self::s($p['nama'] ?? ''),
                        'aktif' => (bool) ($p['aktif'] ?? true),
                        'prioritas' => (int) ($p['prioritas'] ?? 0),
                    ]);
                    $no = 0;
                    foreach ($p['tahapan'] as $t) {
                        $no++;
                        $row->tahapan()->create([
                            'urutan' => $no, 'peran' => $t['peran'],
                            'aturan' => self::s($t['aturan'] ?? 'SATU_CUKUP') ?: 'SATU_CUKUP',
                            'min_hari' => isset($t['min_hari']) ? (int) $t['min_hari'] : null,
                            'orang_user_id' => self::s($t['orang_user_id'] ?? '') === ''
                                ? null : self::s($t['orang_user_id']),
                        ]);
                    }
                    $out[] = $this->ringkas($row->fresh());
                }

                return $out;
            });

            return $keluar;
        }, 201);
    }

    /** Dry-run the chain a request would freeze, without filing anything. */
    public function preview(Request $r): JsonResponse
    {
        $d = $r->validate([
            'divisi_id' => ['nullable', 'string', 'max:64'],
            'jenis' => ['required', 'string', 'max:8'],
            'dari' => ['required', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->run(function () use ($d): array {
            $jenis = HrisRequestService::assertJenis(self::s($d['jenis'] ?? ''));
            $sampai = self::s($d['sampai'] ?? '') === '' ? $d['dari'] : $d['sampai'];
            $hari = HrisRequestService::hariInclusive($d['dari'], $sampai);
            $tahapan = $this->kebijakan->preview(self::s($d['divisi_id'] ?? ''), $jenis, $hari);

            return ['jenis' => $jenis, 'hari' => $hari, 'tahapan' => $tahapan];
        });
    }

    private function ringkas(HrisIzinPolicy $p): array
    {
        $tahapan = [];
        foreach ($p->tahapan()->orderBy('urutan')->get() as $t) {
            $tahapan[] = ['id' => $t->id, 'urutan' => (int) $t->urutan, 'peran' => $t->peran,
                'aturan' => $t->aturan, 'min_hari' => $t->min_hari === null ? null : (int) $t->min_hari,
                'orang_user_id' => $t->orang_user_id];
        }

        return ['id' => $p->id, 'divisi_id' => $p->divisi_id, 'jenis' => $p->jenis,
            'nama' => $p->nama, 'aktif' => (bool) $p->aktif, 'prioritas' => (int) $p->prioritas,
            'tahapan' => $tahapan];
    }
}
