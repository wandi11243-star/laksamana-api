<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisPelanggaran;

/**
 * Discipline record (S4), rebuilt in HRIS: pelanggaran/SP per person.
 * Status-driven (AKTIF/DIBATALKAN) — rows are never hard-deleted, so past
 * scores stay explainable. Reads are scoped by Lingkup.
 */
final class HrisDisiplinService
{
    public const TINGKAT = ['RINGAN' => 10, 'SEDANG' => 25, 'BERAT' => 50];

    public function __construct(
        private readonly HrisAuditService $audit,
        private readonly AccountRepository $users,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** @var array<string,string> user_id → display name (best-effort, per request) */
    private array $namaCache = [];

    private function namaUser(string $userId): string
    {
        if (! isset($this->namaCache[$userId])) {
            try {
                $u = $this->users->userById($userId);
                $this->namaCache[$userId] = $u ? (string) ($u['name'] ?? $userId) : ($this->users->archivedName($userId) ?? $userId);
            } catch (\Throwable) {
                $this->namaCache[$userId] = $userId;
            }
        }

        return $this->namaCache[$userId];
    }

    /**
     * Pre-warm the per-request name cache in ONE query (twin of
     * HrisRequestService::hangatkanNama for the disiplin list).
     *
     * @param  array<int,string>  $userIds
     */
    private function hangatkanNama(array $userIds): void
    {
        $kurang = [];
        foreach ($userIds as $u) {
            $u = is_array($u) || is_object($u) ? '' : trim((string) $u);
            if ($u !== '' && ! isset($this->namaCache[$u])) {
                $kurang[] = $u;
            }
        }
        if ($kurang === []) {
            return;
        }
        try {
            foreach ($this->users->namesByIds($kurang) as $id => $nama) {
                $id = (string) $id;
                $this->namaCache[$id] = $nama !== '' ? $nama : $id;
            }
        } catch (\Throwable) {
            // Best-effort: unknown names fall back per row in namaUser().
        }
        foreach ($kurang as $u) {
            $this->namaCache[$u] ??= $u;
        }
    }

    public static function assertTingkat(string $t): string
    {
        $t = strtoupper(trim($t));
        if (! isset(self::TINGKAT[$t])) {
            throw new HrisError('validation_failed', 'Tingkat harus RINGAN, SEDANG, atau BERAT.', 422);
        }

        return $t;
    }

    /** @param  array<int,string>|null  $userIds */
    public function list(?array $userIds, string $dari, string $sampai): array
    {
        $dari = PunchRules::tglValid($dari);
        $sampai = PunchRules::tglValid($sampai);
        $q = HrisPelanggaran::query()->orderBy('tanggal')->orderBy('created_at');
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }
        if ($dari !== '' && $sampai !== '') {
            if ($sampai < $dari) {
                [$dari, $sampai] = [$sampai, $dari];
            }
            $q->whereBetween('tanggal', [$dari, $sampai]);
        }
        $out = [];
        $rows = $q->limit(500)->get();
        $this->hangatkanNama($rows->pluck('user_id')->all());
        foreach ($rows as $r) {
            $out[] = $this->shape($r);
        }

        return $out;
    }

    public function create(array $in, string $by): HrisPelanggaran
    {
        $uid = self::s($in['user_id'] ?? $in['user'] ?? '');
        if ($uid === '') {
            throw new HrisError('validation_failed', 'Pelanggaran butuh user.', 422);
        }
        $tgl = PunchRules::tglValid($in['tanggal'] ?? '');
        if ($tgl === '') {
            throw new HrisError('validation_failed', 'Tanggal harus YYYY-MM-DD.', 422);
        }
        $row = HrisPelanggaran::query()->create([
            'user_id' => $uid, 'tanggal' => $tgl,
            'jenis' => mb_substr(self::s($in['jenis'] ?? ''), 0, 64),
            'tingkat' => self::assertTingkat(self::s($in['tingkat'] ?? 'RINGAN')),
            'sp_ke' => max(0, (int) ($in['sp_ke'] ?? 0)),
            'keterangan' => mb_substr(self::s($in['keterangan'] ?? ''), 0, 255),
            'status' => 'AKTIF', 'dibuat_oleh' => mb_substr($by, 0, 120),
        ]);
        $this->audit->record($by, 'pelanggaran_dibuat', 'hris_pelanggaran', $row->id, ['user_id' => $uid]);

        return $row;
    }

    public function batal(string $id, string $by): HrisPelanggaran
    {
        $row = HrisPelanggaran::query()->find(self::s($id));
        if (! $row) {
            throw new HrisError('not_found', 'Pelanggaran tidak ada.', 404);
        }
        $row->fill(['status' => 'DIBATALKAN'])->save();
        $this->audit->record($by, 'pelanggaran_dibatalkan', 'hris_pelanggaran', $row->id, []);

        return $row->fresh();
    }

    public function shape(HrisPelanggaran $r): array
    {
        $nama = $this->namaUser($r->user_id);

        return [
            'id' => $r->id, 'user_id' => $r->user_id, 'nama' => $nama,
            'tanggal' => $r->tanggal->format('Y-m-d'),
            'jenis' => $r->jenis, 'tingkat' => $r->tingkat, 'sp_ke' => (int) $r->sp_ke,
            'keterangan' => $r->keterangan, 'status' => $r->status,
            'dibuat_oleh' => $r->dibuat_oleh, 'berubah' => (int) $r->version,
        ];
    }
}
