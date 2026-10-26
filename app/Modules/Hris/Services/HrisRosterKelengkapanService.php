<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisRosterSimpan;
use App\Modules\Hris\Models\HrisRosterStatus;

/**
 * Next-month roster completeness per shift Divisi (Kelola → Roster and the
 * heads' deadline reminder) plus the "Tandai selesai" flag. A changing
 * roster save clears the flag in HrisRosterService::simpan.
 */
final class HrisRosterKelengkapanService
{
    public function __construct(
        private readonly HrisRosterService $roster,
        private readonly HrisSettingsService $settings,
        private readonly HrisDivisiService $divisi,
        private readonly HrisPeriodeKunci $periode,
        private readonly HrisAuditService $audit,
        private readonly OfficeAccess $access,
    ) {}

    public function ringkasan(string $bulan, ?array $allowed = null): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }
        $this->divisi->list(false);
        $prev = date('Y-m', strtotime($bulan.'-01 -1 month'));
        $mulai = sprintf('%s-%02d', $prev, (int) $this->settings->get('rosterHariMulai', 20));
        $tenggat = date('Y-m-t', strtotime($prev.'-01'));
        $daftar = HrisDivisi::query()->where('jenis', 'shift')->where('aktif', true)->orderBy('urutan')->get();
        $out = [];
        foreach ($daftar as $d) {
            if ($allowed !== null && ! in_array((string) $d->kode, $allowed, true)) {
                continue;
            }
            $grid = $this->roster->bulan($bulan, (string) $d->kode);
            $dari = $bulan.'-01';
            $sampai = date('Y-m-t', strtotime($dari));
            $people = HrisKaryawan::query()->where('divisi_id', $d->id)->where(function ($q) use ($sampai) {
                $q->whereNull('tanggal_gabung')->orWhere('tanggal_gabung', '<=', $sampai);
            })->where(function ($q) use ($dari) {
                $q->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>=', $dari);
            })->get(['user_id', 'tanggal_gabung', 'tanggal_keluar']);
            $uids = $people->pluck('user_id')->map(fn ($id) => (string) $id)->all();
            $filled = collect($grid['sel'])->filter(fn ($c) => in_array((string) $c['u'], $uids, true) && trim((string) $c['t']) !== '')->count();
            $required = 0;
            foreach ($people as $p) {
                $a = max(strtotime($dari), $p->tanggal_gabung ? strtotime((string) $p->tanggal_gabung) : strtotime($dari));
                $b = min(strtotime($sampai), $p->tanggal_keluar ? strtotime((string) $p->tanggal_keluar) : strtotime($sampai));
                if ($a <= $b) {
                    $required += (int) floor(($b - $a) / 86400) + 1;
                }
            }
            $status = HrisRosterStatus::query()->where('bulan', $bulan)->where('divisi_id', $d->id)->first();
            $last = HrisRosterSimpan::query()->whereJsonContains('divisi', (string) $d->kode)
                ->where('tanggal_dari', '<=', $sampai)->where('tanggal_sampai', '>=', $dari)->orderByDesc('waktu')->first();
            $heads = [];
            foreach ($this->divisi->kepala($d) as $id) {
                $u = $this->access->userById((string) $id);
                $heads[] = ['user_id' => (string) $id, 'nama' => (string) ($u['name'] ?? $u['nama'] ?? $id)];
            }
            $out[] = ['divisi_id' => (string) $d->id, 'divisi' => (string) $d->nama, 'kode' => (string) $d->kode,
                'kepala' => $heads, 'kru' => $people->count(), 'sel_wajib' => $required, 'sel_terisi' => $filled,
                'persen' => $required ? (int) floor(100 * $filled / $required) : 100, 'sel_kosong' => max(0, $required - $filled),
                'simpan_terakhir' => $last ? ['at' => (int) $last->waktu, 'oleh' => (string) $last->aktor] : null,
                'selesai' => $status && $status->selesai_at ? ['at' => (int) $status->selesai_at,
                    'oleh_id' => (string) $status->selesai_oleh_id, 'oleh' => (string) $status->selesai_oleh] : null,
                'peringatan' => count($this->roster->peringatanBulan($bulan, (string) $d->kode))];
        }

        return ['bulan' => $bulan, 'mulai' => $mulai, 'tenggat' => $tenggat,
            'terkunci' => $this->periode->terkunci($bulan), 'divisi' => $out];
    }

    public function tandai(string $bulan, string $divisiId, bool $selesai, ?int $berubah, string $userId, string $nama): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }
        $this->periode->pastikanTerbuka($bulan);
        $d = HrisDivisi::query()->where('jenis', 'shift')->find($divisiId);
        if (! $d) {
            throw new HrisError('not_found', 'Divisi roster tidak ada.', 404);
        }
        $status = HrisRosterStatus::query()->firstOrNew(['bulan' => $bulan, 'divisi_id' => $d->id]);
        if ($status->exists && $berubah !== null && $status->version !== $berubah) {
            throw new HrisError('conflict', 'Status roster sudah berubah. Muat ulang dulu.', 409);
        }
        $status->fill(['selesai_at' => $selesai ? PunchRules::ms() : null,
            'selesai_oleh_id' => $selesai ? $userId : null, 'selesai_oleh' => $selesai ? $nama : null]);
        $status->save();
        $this->audit->record($userId, $selesai ? 'roster_selesai' : 'roster_selesai_dibatalkan', 'hris_roster_status', $status->id,
            ['bulan' => $bulan, 'divisi_id' => $d->id]);
        $summary = $this->ringkasan($bulan, [(string) $d->kode]);
        $item = $summary['divisi'][0] ?? [];

        return ['bulan' => $bulan, 'divisi_id' => (string) $d->id, 'selesai' => $item['selesai'] ?? null,
            'sel_kosong' => $item['sel_kosong'] ?? 0, 'berubah' => (int) $status->version];
    }
}
