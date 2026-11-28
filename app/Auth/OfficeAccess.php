<?php

namespace App\Auth;

use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisGerbang;
use App\Support\Divisi;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Throwable;

/**
 * WHO MAY OPEN / ADMINISTER WHICH MODULE — port of account-mysql/lib_account_mysql.php
 * (modul_untuk, admin_modul_untuk, modul_bawaan_untuk, aturan_terbatas, …).
 *
 * This is the single truth table for the whole API: Sanctum-authenticated v1
 * routes, the legacy session token routes, and the legacy account-api all
 * call these methods. Rules kept EXACTLY as in the legacy file, including
 * their order (see comments) — each one fixed a real incident there:
 *
 *  0. built-in access. radar for EVERY account (legacy 27 Sep 2026: "semua
 *     orang bisa lihat"; money figures are hidden on the Radar screen for
 *     non-Heads, not here). Then from the Tim column (whole-word match):
 *       jadwal  <- shift crew words | hrd/hr/ceo | admin of * or jadwal
 *       dw      <- hrd/hr/ceo | admin of * or dw | division head
 *  1. grants '*' access=1  -> every ACTIVE module
 *  2. per-module grants    -> access=1 adds, access=0 removes (also removes from '*')
 *  3. restricted modules (dw): removed unless allowed — EXCEPT an explicit
 *     per-module grant row is honoured; '*' alone never reaches dw.
 *
 * Admin modules = rows of `admins`, plus jadwal+dw for Tim hrd/hr (no deny).
 *
 * Failure policy (also legacy): errors while resolving built-in/restricted
 * access must never break login — built-in falls back to radar only, the
 * restricted check falls back to "keep".
 *
 * Registered as a scoped singleton: the per-request caches mirror the
 * `static $cache` arrays of the legacy functions.
 */
class OfficeAccess
{
    /** @var array<string,?array> */
    private array $userCache = [];

    /** @var array<string,array> */
    private array $adminCache = [];

    /** @var array<string,array> */
    private array $builtinCache = [];

    /** @var array<string,array<int,string>> */
    private array $modulesCache = [];

    private ?array $activeModules = null;

    private ?array $inactiveModules = null;

    /** @return array<string,true> registered modules switched off in Kelola Akses. */
    public function inactiveModules(): array
    {
        if ($this->inactiveModules !== null) {
            return $this->inactiveModules;
        }
        $out = [];
        try {
            foreach ($this->users->moduleRows(true) as $m) {
                if (! $m['active']) {
                    $out[$m['key']] = true;
                }
            }
        } catch (Throwable) {
            // cannot read the registry = keep access as is
        }

        return $this->inactiveModules = $out;
    }

    public function __construct(
        private readonly AccountRepository $users,
        private readonly Divisi $divisi,
        private readonly AuthFactory $auth,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    // ---------------------------------------------------------------- users

    public const HR_COLUMNS = [
        'branch' => 'branch',
        'organization' => 'organization',
        'jobPosition' => 'job_position',
        'jobLevel' => 'job_level',
        'employmentStatus' => 'employment_status',
        'joinDate' => 'join_date',
    ];

    /** @return array<string,mixed>|null */
    public function userById(string $id): ?array
    {
        $id = self::s($id);
        if (array_key_exists($id, $this->userCache)) {
            return $this->userCache[$id];
        }
        // #427: a Pekerja Harian principal (`dw:<dwId>`) is not a User; it gets a
        // User-shaped row (no PIN, no modules) so HRIS code never crashes on it.
        if (HrisDwAkun::dwIdDari($id) !== null) {
            return $this->userCache[$id] = app(HrisDwAkunService::class)->barisPrincipal($id);
        }
        // The token owner is already loaded by Sanctum from the same legacy
        // `users` row: reuse it instead of SELECTing it again. Only a
        // complete row may seed the cache — changePin compares the PIN, me
        // reads email and the HR columns. On core the shapes differ
        // (nama/name, ULID keys), so only the legacy table seeds.
        $me = $this->auth->user();
        if (! AccountRepository::onCore() && $me instanceof AccountUser && (string) $me->getKey() === $id) {
            $row = $me->getAttributes();
            if (isset($row['name'], $row['pin'], $row['keterangan'])) {
                $row['email'] ??= '';

                return $this->userCache[$id] = $row;
            }
        }

        return $this->userCache[$id] = $this->users->userById($id);
    }

    public function forgetUser(string $id): void
    {
        unset($this->userCache[$id], $this->adminCache[$id], $this->builtinCache[$id], $this->modulesCache[$id]);
    }

    /**
     * Name OR username + PIN, active only. Username first; an empty username
     * never matches (otherwise an empty login would grab the first user
     * without a username).
     *
     * @return array<string,mixed>|null
     */
    public function userByCredentials(string $login, string $pin): ?array
    {
        return $this->users->userByCredentials($login, $pin);
    }

    // ---------------------------------------------------------------- rules
    //
    // The Tim word lists live on Divisi (single copy); the access RULES that
    // read them stay here.

    /** Whole-word match on the Tim column: "Barista" is not "bar". */
    public static function timCocok(?string $keterangan, array $daftar): bool
    {
        return Divisi::timCocok($keterangan, $daftar);
    }

    /** Rule descriptions sent to the Kelola Akses screen (bawaan / terbatas / adminBawaan). */
    public static function aturanBawaan(): array
    {
        return [
            ['module' => 'jadwal', 'tim' => Divisi::TIM_BAWAAN_JADWAL, 'adminModul' => true],
            ['module' => 'dw', 'tim' => Divisi::TIM_BOLEH_DW, 'adminModul' => true],
        ];
    }

    public static function aturanTerbatas(): array
    {
        return [['module' => 'dw', 'tim' => Divisi::TIM_BOLEH_DW, 'adminModul' => true, 'head' => true]];
    }

    public static function aturanAdminBawaan(): array
    {
        return [['modules' => Divisi::MODUL_ADMIN_BAWAAN, 'tim' => Divisi::TIM_ADMIN_ROSTER]];
    }

    // ---------------------------------------------------------------- heads

    /** @return array<string,array<int,string>> userId => [divisi…] */
    public function headMap(): array
    {
        return $this->divisi->headMap();
    }

    public function isHead(string $userId): bool
    {
        return $this->divisi->isHead($userId);
    }

    /** @return array<int,string> */
    public function headDivisi(string $userId): array
    {
        return $this->divisi->headDivisi($userId);
    }

    // ------------------------------------------------------------ resolution

    public function activeModules(): array
    {
        return $this->activeModules ??= $this->users->activeModuleKeys();
    }

    /** @return array<int,string> modules this user ADMINISTERS ('*' = superadmin). */
    public function adminModules(string $userId): array
    {
        $uid = self::s($userId);
        if (isset($this->adminCache[$uid])) {
            return $this->adminCache[$uid];
        }
        if (HrisDwAkun::dwIdDari($uid) !== null) {
            return $this->adminCache[$uid] = [];
        }
        $out = $this->users->adminModules($uid);
        if (! in_array('*', $out, true)) {
            try {
                $u = $this->userById($uid);
                if ($u && self::timCocok(self::s($u['keterangan']), Divisi::TIM_ADMIN_ROSTER)) {
                    foreach (Divisi::MODUL_ADMIN_BAWAAN as $k) {
                        if (! in_array($k, $out, true)) {
                            $out[] = $k;
                        }
                    }
                }
            } catch (Throwable) {
                // legacy: stay silent, fall back to table rows only
            }
        }

        return $this->adminCache[$uid] = $out;
    }

    public function isSuperadmin(string $userId): bool
    {
        return in_array('*', $this->adminModules($userId), true);
    }

    public function isModuleAdmin(string $userId, string $module): bool
    {
        $adm = $this->adminModules($userId);

        return in_array('*', $adm, true) || in_array($module, $adm, true);
    }

    /** @return array<int,string> modules granted WITHOUT a checkbox (Tim column / admin / head). */
    public function builtinModules(string $userId): array
    {
        $uid = self::s($userId);
        if (isset($this->builtinCache[$uid])) {
            return $this->builtinCache[$uid];
        }
        // radar and hris for every account, OUTSIDE the try: they depend on
        // nothing that can fail below, so an error there must not take them
        // away (legacy modul_bawaan_untuk; hris because every crew member
        // punches, #299). An explicit per-user access=0 grant still removes
        // them, since grants are applied after built-ins in modules().
        // hris narrows to Karyawan once HRIS_HANYA_KARYAWAN is on (E10,
        // ADR-0012); HrisGerbang fails open.
        $hris = app(HrisGerbang::class)->bolehBawaan($uid) ? ['hris'] : [];
        $out = ['radar', ...$hris];
        try {
            $u = $this->userById($uid);
            $ket = $u ? self::s($u['keterangan']) : '';
            $adm = $this->adminModules($uid);
            if (self::timCocok($ket, Divisi::TIM_BAWAAN_JADWAL)
                || in_array('*', $adm, true) || in_array('jadwal', $adm, true)) {
                $out[] = 'jadwal';
            }
            // isHead() asked LAST: it is the only check that costs a lookup.
            if (self::timCocok($ket, Divisi::TIM_BOLEH_DW)
                || in_array('*', $adm, true) || in_array('dw', $adm, true)
                || $this->isHead($uid)) {
                $out[] = 'dw';
            }
        } catch (Throwable) {
            $out = ['radar', ...$hris];
        }

        return $this->builtinCache[$uid] = $out;
    }

    private function allowedRestricted(string $userId, array $rule): bool
    {
        try {
            $u = $this->userById($userId);
            $ket = $u ? self::s($u['keterangan']) : '';
            $adm = $this->adminModules($userId);
            if (in_array('*', $adm, true)) {
                return true;
            }
            if (! empty($rule['adminModul']) && in_array($rule['module'], $adm, true)) {
                return true;
            }
            if (self::timCocok($ket, $rule['tim'])) {
                return true;
            }

            return ! empty($rule['head']) && $this->isHead($userId);
        } catch (Throwable) {
            return true; // cannot verify = do NOT revoke (legacy rule)
        }
    }

    /** @return array<int,string> modules this user may OPEN (sorted). */
    public function modules(string $userId): array
    {
        $uid = self::s($userId);
        if (isset($this->modulesCache[$uid])) {
            return $this->modulesCache[$uid];
        }
        // #427: a DW principal holds no module at all (RequireModule lets it reach only the HRIS DW screens).
        if (HrisDwAkun::dwIdDari($uid) !== null) {
            return $this->modulesCache[$uid] = [];
        }

        return $this->modulesCache[$uid] = $this->resolveModules($uid);
    }

    /** The rule evaluation, once per user per request (see modules()). */
    private function resolveModules(string $uid): array
    {
        $rows = $this->users->grantRows($uid);

        $eff = [];
        foreach ($this->builtinModules($uid) as $k) {          // 0) built-in
            $eff[$k] = true;
        }
        foreach ($rows as $g) {                                // 1) '*'
            if ($g['module'] !== '*') {
                continue;
            }
            if ($g['access'] === 1) {
                foreach ($this->activeModules() as $k) {
                    $eff[$k] = true;
                }
            }
        }
        $explicit = [];
        foreach ($rows as $g) {                                // 2) per module
            $m = $g['module'];
            if ($m === '' || $m === '*') {
                continue;
            }
            if ($g['access'] === 1) {
                $eff[$m] = true;
                $explicit[$m] = true;
            } else {
                unset($eff[$m]);
            }
        }
        foreach (self::aturanTerbatas() as $r) {               // 3) restricted
            if (! isset($eff[$r['module']]) || isset($explicit[$r['module']])) {
                continue;
            }
            if (! $this->allowedRestricted($uid, $r)) {
                unset($eff[$r['module']]);
            }
        }
        // 4) a module switched off in Kelola Akses is closed for everyone,
        //    built-ins and explicit grants included
        foreach ($this->inactiveModules() as $k => $_) {
            unset($eff[$k]);
        }
        $out = array_keys($eff);
        sort($out);

        return array_values(array_map('strval', $out));
    }

    public function hasModule(string $userId, string $module): bool
    {
        $mods = $this->modules($userId);

        return in_array('*', $mods, true) || in_array($module, $mods, true);
    }

    /** Raw grant rows (for the Kelola Akses checkboxes). */
    public function rawGrants(string $userId, int $access): array
    {
        return $this->users->grantModulesByAccess($userId, $access);
    }

    /**
     * The identity payload every consumer needs (legacy `whoami` shape).
     *
     * @return array<string,mixed>
     */
    public function profile(array $u): array
    {
        $id = self::s($u['id']);

        return [
            'id' => $id,
            'name' => self::s($u['name']),
            'username' => self::s($u['username'] ?? ''),
            'keterangan' => self::s($u['keterangan'] ?? ''),
            'modules' => $this->modules($id),
            'adminModules' => $this->adminModules($id),
            'headDivisi' => $this->headDivisi($id),
        ];
    }
}
