<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisKaryawan;
use App\Support\Teks;

/**
 * HrisRequestGuard — the ONE copy of the crew request-flow mechanics.
 *
 * CUTI/PH/IZIN requests, ubah shift, koreksi absen and profile changes
 * grew the same helpers independently (name cache, active-employee gate,
 * head-scope decision gate, head queue, shift-def snapshot). The next
 * semantic fix must land here once instead of in 2 of 3 places.
 *
 * Host requirements (only the cores each host actually calls need them):
 * - $this->users (AccountRepository: namesByIds/userById/userUlid) for
 *   the name cache and the karyawanAktifInti core.
 * - $this->divisi (HrisDivisiService: petaKepala + shift list) and
 *   $this->access (OfficeAccess: isModuleAdmin) for the decision cores.
 * - ringkas($row, $nama, $divisi) and butuhHr($row) on the host for the
 *   head-queue core.
 *
 * Per-flow user-facing wording is NOT unified: each flow keeps a thin
 * wrapper passing its exact message (plan 022 STOP condition).
 */
trait HrisRequestGuard
{
    /** @var array<string,string> user_id → display name (best-effort, per request) */
    protected array $namaCache = [];

    protected function namaUser(string $userId): string
    {
        if (! isset($this->namaCache[$userId])) {
            try {
                $u = $this->users->userById($userId);
                $this->namaCache[$userId] = $u ? (string) ($u['name'] ?? $userId) : $userId;
            } catch (\Throwable) {
                $this->namaCache[$userId] = $userId;
            }
        }

        return $this->namaCache[$userId];
    }

    /**
     * Pre-warm the per-request name cache for a batch of user ids in ONE
     * query, so list shaping does not query once per distinct user.
     *
     * @param  array<int,string>  $userIds
     */
    public function hangatkanNama(array $userIds): void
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

    /**
     * The employee must exist on both sides and still be employed. Returns
     * the [User row, Karyawan] pair for the caller to shape.
     *
     * The default message differs per flow, so each flow keeps a thin
     * karyawanAktif() wrapper passing its exact wording; the priority
     * (utamakanPesan) messages are identical everywhere and live here.
     *
     * @return array{0:array<string,mixed>,1:HrisKaryawan}
     */
    protected function karyawanAktifInti(string $uid, string $pesanUmum, bool $utamakanPesan = false): array
    {
        $u = $this->users->userById($uid);
        if (! $u || (int) ($u['active'] ?? 0) !== 1) {
            throw new HrisError('karyawan_nonaktif',
                $utamakanPesan ? 'User sudah nonaktif; penerapan dibatalkan.' : $pesanUmum, 422);
        }
        $k = HrisKaryawan::query()->with(['divisi', 'jabatan'])->where('user_id', $uid)->first();
        if (! $k || ($k->tanggal_keluar !== null && $k->tanggal_keluar->format('Y-m-d') < PunchRules::tglWib(PunchRules::ms()))) {
            throw new HrisError('karyawan_nonaktif',
                $utamakanPesan ? 'Karyawan sudah keluar; penerapan dibatalkan.' : $pesanUmum, 422);
        }

        return [$u, $k];
    }

    /**
     * Head in current scope (never self) or HR fallback (division without
     * a head, or the requester is a head themself). The two single-step
     * flows differ only in the flow label inside the two user-facing
     * messages, so each keeps a thin assertBolehPutus() wrapper passing
     * its exact wording; the self-decision message is shared.
     */
    protected function assertBolehPutusInti(string $uid, string $requesterUserId, bool $hrPengganti,
        string $pesanKosong, string $pesanAkhir): void
    {
        if ($uid === '') {
            throw new HrisError('forbidden', $pesanKosong, 403);
        }
        if (Teks::s($requesterUserId) === $uid) {
            throw new HrisError('forbidden', 'Pengajuan sendiri tidak bisa diputus sendiri.', 403);
        }
        $k = HrisKaryawan::query()->where('user_id', $requesterUserId)->first();
        $peta = $this->divisi->petaKepala();
        if ($k && in_array((string) $k->divisi_id, $peta[$uid] ?? [], true)) {
            return;
        }
        if ($this->access->isModuleAdmin($uid, 'hris') && $hrPengganti) {
            return;
        }
        throw new HrisError('forbidden', $pesanAkhir, 403);
    }
}
