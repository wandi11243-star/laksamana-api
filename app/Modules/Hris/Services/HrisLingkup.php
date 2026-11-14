<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\OfficeAccess;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;

/**
 * Lingkup for HRIS screens (CONTEXT.md): whose data a User may see or change.
 *
 *   sendiri — every crew member: their own punches and faces only.
 *   divisi  — a Kepala Divisi: their divisions' punches and queues (never
 *             their own queue decision — no self-approval).
 *   semua   — HR: module admins of hris plus the `hr` id list in settings;
 *             may decide their own queued punch.
 *
 * Enforced on the server; the subject is always the token holder.
 */
final class HrisLingkup
{
    public function __construct(
        private readonly OfficeAccess $access,
        private readonly Divisi $divisi,
        private readonly JadwalService $jadwal,
        private readonly HrisSettingsService $settings,
    ) {}

    private static function id(array $me): string
    {
        return trim((string) ($me['id'] ?? ''));
    }

    public function isHr(array $me): bool
    {
        $id = self::id($me);
        if ($id === '') {
            return false;
        }
        if ($this->access->isModuleAdmin($id, 'hris')) {
            return true;
        }
        $hr = $this->settings->get('hr', []);

        return is_array($hr) && in_array($id, $hr, true);
    }

    /** Whether the user is named in the recruitment approver setting. */
    public function isPenyetujuRekrutmen(array $me): bool
    {
        $id = self::id($me);
        if ($id === '') {
            return false;
        }
        $ids = $this->settings->get('rekrutmenPenyetuju', []);

        return is_array($ids) && in_array($id, $ids, true);
    }

    public function isHead(array $me): bool
    {
        return $this->divisi->isHead(self::id($me));
    }

    /**
     * Finance is an explicit list in HRIS settings, not a module access —
     * the Office `finance` module is a different product area. Being HR does
     * not make someone Finance: Finance's job is to check HR's draft.
     */
    public function isFinance(array $me): bool
    {
        $id = self::id($me);
        if ($id === '') {
            return false;
        }
        $finance = $this->settings->get('finance', []);

        return is_array($finance) && in_array($id, $finance, true);
    }

    /** @return array<int,string> divisions the user heads */
    public function headDivisi(array $me): array
    {
        return $this->divisi->headDivisi(self::id($me));
    }

    public function lingkup(array $me): string
    {
        if ($this->isHr($me)) {
            return 'semua';
        }

        return $this->isHead($me) ? 'divisi' : 'sendiri';
    }

    /**
     * User ids the caller may READ punches/faces of. null = everyone (HR
     * without a filter). Throws 403 when a head asks for a foreign user.
     *
     * @return array<int,string>|null
     */
    public function scopeUsers(array $me, ?string $requested): ?array
    {
        $id = self::id($me);
        if ($this->isHr($me)) {
            return ($requested !== null && $requested !== '') ? [$requested] : null;
        }
        if ($this->isHead($me)) {
            $allowed = $this->divisionMemberIds($me);
            if ($requested !== null && $requested !== '') {
                if (! in_array($requested, $allowed, true)) {
                    throw new HrisError('forbidden', 'Hanya HR dan Kepala Divisi yang boleh melihat data orang lain.', 403);
                }

                return [$requested];
            }

            return $allowed;
        }

        return [$id];
    }

    /** @return array<int,string>|null null = everyone (HR) */
    public function queueScope(array $me): ?array
    {
        if ($this->isHr($me)) {
            return null;
        }
        if ($this->isHead($me)) {
            return $this->divisionMemberIds($me);
        }
        throw new HrisError('forbidden', 'Antrean hanya untuk HR dan Kepala Divisi.', 403);
    }

    /**
     * May $me decide the punch of $punchUserId? HR may decide any punch,
     * their own included (owner decision 2026-10-17: a small team often has
     * no second HR); the decision is still recorded under their name. Heads
     * decide their divisions' punches, never their own.
     */
    public function assertMayDecide(array $me, string $punchUserId): void
    {
        if ($this->isHr($me)) {
            return;
        }
        if ($punchUserId === self::id($me)) {
            throw new HrisError('forbidden', 'Absen sendiri tidak bisa diputus sendiri; minta HR atau Kepala Divisi lain.', 403);
        }
        if ($this->isHead($me)
            && in_array($punchUserId, $this->divisionMemberIds($me), true)) {
            return;
        }
        throw new HrisError('forbidden', 'Keputusan antrean hanya oleh HR atau Kepala Divisi yang bersangkutan.', 403);
    }

    /** May $me open the rows of $userId? Throws 403 otherwise. */
    public function assertCanSee(array $me, string $userId): void
    {
        $scope = $this->scopeUsers($me, $userId);
        if ($scope !== null && ! in_array($userId, $scope, true)) {
            throw new HrisError('forbidden', 'Tidak berhak melihat data ini.', 403);
        }
    }

    /**
     * Name picker source for HR screens (Penilaian, Disiplin, Rekap): every
     * roster member with display name and division, whether or not they
     * enrolled a face. HR sees everyone; heads their divisions; crew are
     * refused (their screens never need another person's id).
     *
     * @return array<int,array{id:string,nama:string,divisi:string}>
     */
    public function daftarPengguna(array $me): array
    {
        if (! $this->isHr($me) && ! $this->isHead($me)) {
            throw new HrisError('forbidden', 'Daftar pengguna hanya untuk HR dan Kepala Divisi.', 403);
        }
        $boleh = $this->isHr($me) ? null : $this->divisionMemberIds($me);
        try {
            $rows = $this->jadwal->rosterWithDivisi();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $uid = trim((string) ($r['id'] ?? $r['user_id'] ?? ''));
            if ($uid === '') {
                continue;
            }
            if ($boleh !== null && ! in_array($uid, $boleh, true)) {
                continue;
            }
            $out[] = ['id' => $uid,
                'nama' => trim((string) ($r['name'] ?? $r['nama'] ?? $uid)) ?: $uid,
                'divisi' => (string) ($r['divisi'] ?? '')];
        }
        usort($out, fn ($a, $b) => strcmp((string) $a['nama'], (string) $b['nama'])
            ?: strcmp((string) $a['id'], (string) $b['id']));

        return $out;
    }

    public function assertHr(array $me, string $apa): void
    {
        if (! $this->isHr($me)) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HR/admin modul HRIS.', 403);
        }
    }

    public function assertHrAtauFinance(array $me, string $apa): void
    {
        if (! $this->isHr($me) && ! $this->isFinance($me)) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HR atau Finance.', 403);
        }
    }

    /** Finance alone approves or returns a payroll draft. */
    public function assertFinance(array $me, string $apa): void
    {
        if (! $this->isFinance($me)) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan Finance.', 403);
        }
    }

    /** Finance or the owner may return a payroll draft to HR. */
    public function assertFinanceAtauPemilik(array $me, string $apa): void
    {
        if (! $this->isFinance($me) && ! $this->isPemilik($me)) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan Finance atau pemilik.', 403);
        }
    }

    /** Whether the user is the payroll owner (superadmin). */
    public function isPemilik(array $me): bool
    {
        return $this->access->isSuperadmin(self::id($me));
    }

    /** @return array<int,string> the nominated Finance user ids */
    public function financeIds(): array
    {
        $finance = $this->settings->get('finance', []);
        if (! is_array($finance)) {
            return [];
        }
        $out = [];
        foreach ($finance as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * The owner's approval (one of the three that lock a run) needs the
     * owner key (superadmin).
     */
    public function assertPemilik(array $me, string $apa): void
    {
        if (! $this->isPemilik($me)) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan pemilik.', 403);
        }
    }

    /** @var array<string,array<int,string>> me id → division members + self (per request) */
    private array $anggotaCache = [];

    /** @return array<int,string> division members + self (self always included) */
    private function divisionMemberIds(array $me): array
    {
        $id = self::id($me);
        if (isset($this->anggotaCache[$id])) {
            return $this->anggotaCache[$id];
        }
        $divs = $this->headDivisi($me);
        $out = [$id];
        try {
            foreach ($this->jadwal->rosterWithDivisi() as $r) {
                $r = (array) $r;
                $uid = trim((string) ($r['id'] ?? $r['user_id'] ?? ''));
                if ($uid === '' || $uid === $id) {
                    continue;
                }
                if (in_array((string) ($r['divisi'] ?? ''), $divs, true) && ! in_array($uid, $out, true)) {
                    $out[] = $uid;
                }
            }
        } catch (\Throwable) {
            // Roster unreadable: the head still sees their own rows.
        }

        return $this->anggotaCache[$id] = array_values($out);
    }
}
