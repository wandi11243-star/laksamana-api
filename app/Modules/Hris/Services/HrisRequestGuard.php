<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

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
}
