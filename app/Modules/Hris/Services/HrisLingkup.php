<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\Middleware\BatasiAgenRekrutmen;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDelegasi;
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

        return (is_array($hr) && in_array($id, $hr, true)) || $this->isAgenAktif($me);
    }

    /** Whether the user is a bot account that may only screen applicants. */
    public function isAgenRekrutmen(array $me): bool
    {
        $id = self::id($me);

        return $id !== '' && in_array($id, (array) $this->settings->get('agenRekrutmen', []), true);
    }

    /**
     * The agent acts as HR only through its limited token, never through any
     * other login of the same account. Off the list means off at once, even
     * while the token still lives.
     */
    public function isAgenAktif(array $me): bool
    {
        $r = request();

        return BatasiAgenRekrutmen::adalahAgen($r)
            && (string) $r->user('sanctum')?->getKey() === self::id($me)
            && $this->isAgenRekrutmen($me);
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
            return array_values(array_unique(array_merge($this->divisionMemberIds($me), $this->delegatedMemberIds($me))));
        }
        // A wakil (F12) decides the queue of the delegated Divisi only.
        if ($this->delegasiAktif($me) !== []) {
            return array_values(array_unique(array_merge([self::id($me)], $this->delegatedMemberIds($me))));
        }
        throw new HrisError('forbidden', 'Antrean hanya untuk HR dan Kepala Divisi.', 403);
    }

    /**
     * May $me decide the punch of $punchUserId? HR may decide any punch,
     * their own included (owner decision 2026-10-17: a small team often has
     * no second HR); the decision is still recorded under their name. Heads
     * decide their divisions' punches, never their own. Returns the
     * `mewakili` identity when a wakil decided, else null.
     *
     * @return array{kepala_user_id:string,kepala_nama:string,divisi:string}|null
     */
    public function assertMayDecide(array $me, string $punchUserId): ?array
    {
        if ($this->isHr($me)) {
            return null;
        }
        if ($punchUserId === self::id($me)) {
            throw new HrisError('forbidden', 'Absen sendiri tidak bisa diputus sendiri; minta HR atau Kepala Divisi lain.', 403);
        }
        if ($this->isHead($me)
            && in_array($punchUserId, $this->divisionMemberIds($me), true)) {
            return null;
        }
        // F12: a wakil decides the punches of the delegated Divisi crew,
        // never the represented Kepala's own punch (that stays with HR).
        $wakil = $this->delegasiAnggota($me, $punchUserId);
        if ($wakil !== null) {
            return $wakil;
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

    /** HR, Finance or the owner: may open every employee's personal data, so their login is kept short. */
    public function pemegangDataPribadi(array $me): bool
    {
        return $this->isHr($me) || $this->isFinance($me) || $this->isPemilik($me);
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

    // ------------------------------------------------------------- delegation (F12)

    /**
     * Divisions where $me may DECIDE the Kepala step: the ones they head plus
     * the ones a wakil delegation covers today. A decision seam only: read
     * scope (lingkup(), scopeUsers, team views) stays on headDivisi().
     *
     * @return array<int,string>
     */
    public function divisiPutus(array $me): array
    {
        $out = $this->headDivisi($me);
        foreach ($this->delegasiAktif($me) as $d) {
            $out[] = (string) $d['divisi'];
        }

        return array_values(array_unique($out));
    }

    /**
     * May $me decide the Kepala step of $div? A real head always; a wakil
     * only while the delegation covers today, and never for a request filed
     * by the Kepala they represent ($requesterId), which stays with HR.
     */
    public function bolehPutusDivisi(array $me, string $div, ?string $requesterId = null): bool
    {
        if (in_array($div, $this->headDivisi($me), true)) {
            return true;
        }

        return $this->mewakiliUntuk($me, $div, $requesterId) !== null;
    }

    /**
     * The delegation $me acts under for $div, or null (a real head acts for
     * themself, so null as well).
     *
     * @return array{kepala_user_id:string,kepala_nama:string,divisi:string}|null
     */
    public function mewakiliUntuk(array $me, string $div, ?string $requesterId = null): ?array
    {
        if (in_array($div, $this->headDivisi($me), true)) {
            return null;
        }
        foreach ($this->delegasiAktif($me) as $d) {
            if ($d['divisi'] === $div && ($requesterId === null || $d['kepala_user_id'] !== $requesterId)) {
                return $d;
            }
        }

        return null;
    }

    /**
     * Whether the Kepala step of $div has someone to decide it: the Divisi
     * has a head AND (some head is not on approved leave today OR a wakil
     * covers today). When false HR takes the step, like a Divisi without head.
     */
    public function kepalaTersedia(string $div, ?string $today = null): bool
    {
        $today ??= self::hariIni();
        $heads = [];
        foreach ($this->divisi->headMap() as $uid => $daftar) {
            if (is_array($daftar) && in_array($div, $daftar, true)) {
                $heads[] = (string) $uid;
            }
        }

        return HrisKetersediaanKepala::tersedia($heads, $div, $today);
    }

    /**
     * Whether HR takes the Kepala step of a request filed by $requesterId in
     * $div: the requester is a Kepala Divisi themself (never self-decided,
     * and a wakil is excluded for the head they represent), the Divisi has
     * no head (office staff), or no head can take it (all on approved leave,
     * no wakil). Same rule as HrisDivisiService::butuhHr, read from the
     * head directory the approval path already uses.
     */
    public function hrMenggantikanKepala(string $requesterId, string $div): bool
    {
        if ($this->divisi->isHead($requesterId)) {
            return true;
        }
        try {
            return $div === Divisi::NONSHIFT || ! $this->kepalaTersedia($div);
        } catch (\Throwable) {
            return true;
        }
    }

    public static function hariIni(): string
    {
        return PunchRules::tglWib(PunchRules::ms());
    }

    /** @var array<string,array<int,array{kepala_user_id:string,kepala_nama:string,divisi:string,sampai:string,divisi_nama:string}>> */
    private array $delegasiCache = [];

    /**
     * Active delegations where $me is the wakil today. A delegation whose
     * Kepala no longer heads that Divisi has lapsed (never chains, never
     * represents a non-head).
     *
     * @return array<int,array{kepala_user_id:string,kepala_nama:string,divisi:string,sampai:string,divisi_nama:string}>
     */
    private function delegasiAktif(array $me): array
    {
        $id = self::id($me);
        if ($id === '') {
            return [];
        }
        $today = self::hariIni();
        $key = $id.'|'.$today.'|'.HrisDelegasi::$rev;
        if (isset($this->delegasiCache[$key])) {
            return $this->delegasiCache[$key];
        }
        $out = [];
        foreach (HrisDelegasi::aktif($today)->where('wakil_user_id', $id)->orderBy('mulai')->get() as $d) {
            if (! in_array($d->divisi, $this->divisi->headDivisi((string) $d->kepala_user_id), true)) {
                continue;
            }
            $out[] = ['kepala_user_id' => (string) $d->kepala_user_id, 'kepala_nama' => (string) $d->kepala_nama,
                'divisi' => (string) $d->divisi, 'divisi_nama' => (string) $d->divisi_nama,
                'sampai' => $d->sampai->format('Y-m-d')];
        }

        return $this->delegasiCache[$key] = $out;
    }

    /** @return array<int,array{kepala_user_id:string,kepala_nama:string,divisi:string,sampai:string,divisi_nama:string}> */
    public function mewakili(array $me): array
    {
        return $this->delegasiAktif($me);
    }

    /** Members of the delegated divisions, minus the represented Kepala (HR's). @return array<int,string> */
    private function delegatedMemberIds(array $me): array
    {
        $delegasi = $this->delegasiAktif($me);
        if ($delegasi === []) {
            return [];
        }
        $dewasa = $this->headDivisi($me);
        $divs = [];
        $kecuali = [];
        foreach ($delegasi as $d) {
            if (in_array($d['divisi'], $dewasa, true)) {
                continue;
            }
            $divs[] = $d['divisi'];
            $kecuali[] = $d['kepala_user_id'];
        }
        $out = [];
        try {
            foreach ($this->jadwal->rosterWithDivisi() as $r) {
                $r = (array) $r;
                $uid = trim((string) ($r['id'] ?? $r['user_id'] ?? ''));
                if ($uid !== '' && in_array((string) ($r['divisi'] ?? ''), $divs, true) && ! in_array($uid, $kecuali, true)) {
                    $out[] = $uid;
                }
            }
        } catch (\Throwable) {
            // Roster unreadable: the wakil sees nothing extra.
        }

        return array_values(array_unique($out));
    }

    /** @return array{kepala_user_id:string,kepala_nama:string,divisi:string}|null */
    private function delegasiAnggota(array $me, string $userId): ?array
    {
        if ($userId === self::id($me) || ! in_array($userId, $this->delegatedMemberIds($me), true)) {
            return null;
        }
        try {
            $div = $this->jadwal->divisiUser($userId);
        } catch (\Throwable) {
            return null;
        }

        return $this->mewakiliUntuk($me, $div, $userId);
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
