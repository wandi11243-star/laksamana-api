<?php

namespace App\Modules\Account\Services;

use App\Auth\AccountRepository;
use App\Auth\CoreAccountRepository;
use App\Auth\LegacySessions;
use App\Auth\OfficeAccess;
use App\Auth\UserSessions;
use App\Modules\Hris\Models\HrisKaryawanArsip;
use App\Support\Modules;

/**
 * Office accounts & module access — port of account-mysql/lib_account_mysql.php.
 *
 * Every public method returns the SAME flat array the legacy aksi_* function
 * returned (error codes included), so the legacy controller can emit it
 * verbatim and v1 controllers can translate it. Rules live here only.
 *
 * Kept on purpose from legacy (see the long comments in the original file):
 *  - login by username OR name + PIN (username wins); PIN may repeat across users
 *  - name/username uniqueness is checked ACROSS both columns
 *  - saveUser writes pin+active always, username & HR columns only when sent
 *  - deleting requires the account to be deactivated first
 *  - the last superadmin cannot drop '*' from itself
 *  - roster managers (admins of `jadwal`, incl. Tim HRD) may edit identity
 *    columns only, and their saves keep the OLD pin/active
 */
class AccountService
{
    public function __construct(
        private readonly OfficeAccess $access,
        private readonly LegacySessions $sessions,
        private readonly AccountRepository $users,
        private readonly UserSessions $logins,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    private static function truthy(mixed $v): bool
    {
        return $v === true || strtoupper(self::s($v)) === 'TRUE';
    }

    public static function hrValue(string $key, mixed $v): string
    {
        $v = self::s($v);
        if ($key === 'joinDate') {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
        }

        return mb_substr($v, 0, 120);
    }

    public static function hrJson(array $u): array
    {
        $out = [];
        foreach (OfficeAccess::HR_COLUMNS as $key => $col) {
            $out[$key] = isset($u[$col]) ? self::s($u[$col]) : '';
        }

        return $out;
    }

    public static function usernameValid(string $v): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9._-]{3,40}$/', $v);
    }

    public static function emailValid(string $v): bool
    {
        return strlen($v) <= 190 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array<int,array<string,mixed>> real rows only (no half-empty ghosts) */
    public function allUsers(): array
    {
        return $this->users->allUsers();
    }

    public function identityClash(string $cand, string $exceptId): ?array
    {
        return $this->users->identityClash($cand, $exceptId);
    }

    // ------------------------------------------------------------ gates

    /** callerName + callerPin must be a superadmin. */
    public function superadmin(array $body): ?array
    {
        $caller = $this->credentialsLimited(self::s($body['callerName'] ?? ''), self::s($body['callerPin'] ?? ''));
        if (! $caller) {
            return null;
        }

        return $this->access->isSuperadmin($caller['id']) ? $caller : null;
    }

    public function moduleAdminByPin(array $body, string $module): ?array
    {
        $caller = $this->credentialsLimited(self::s($body['callerName'] ?? ''), self::s($body['callerPin'] ?? ''));
        if (! $caller) {
            return null;
        }

        return $this->access->isModuleAdmin($caller['id'], $module) ? $caller : null;
    }

    /** Roster manager = admin of `jadwal` (Tim HRD included), proven by the session token. */
    public function rosterManager(array $body): ?array
    {
        $u = $this->sessions->user(self::s($body['sesi'] ?? ''));
        if (! $u) {
            return null;
        }

        return $this->access->isModuleAdmin($u['id'], 'jadwal') ? $u : null;
    }

    /** Same lock as v1 POST auth/login (BatasLogin), so the legacy door is no way around it. */
    public static function terlaluBanyak(string $login): bool
    {
        return BatasLogin::terkunci($login);
    }

    /**
     * Name/username + PIN with the login limiter (LM-SEC-006): the legacy login and
     * the callerName+callerPin gates used to accept unlimited guesses. 5 failures
     * per account lock it for 15 minutes, from any IP (BatasLogin).
     *
     * @return array<string,mixed>|null
     */
    private function credentialsLimited(string $login, string $pin): ?array
    {
        if ($login === '' || self::terlaluBanyak($login)) {
            return null;
        }
        $u = $this->access->userByCredentials($login, $pin);
        if (! $u) {
            BatasLogin::gagal($login);

            return null;
        }
        BatasLogin::berhasil($login);

        return $u;
    }

    // ------------------------------------------------------------ auth

    public function login(string $name, string $pin): array
    {
        $name = self::s($name);
        $pin = self::s($pin);
        if ($name === '' || $pin === '') {
            return ['ok' => false, 'error' => 'missing'];
        }
        if (self::terlaluBanyak($name)) {
            return ['ok' => false, 'error' => 'too_many_attempts'];
        }
        $u = $this->credentialsLimited($name, $pin);
        if (! $u) {
            return ['ok' => false, 'error' => app(KunciPinLemah::class)->terkunci($name, $pin) ? 'akun_dikunci' : 'invalid'];
        }
        app(AlarmPinLemah::class)->login($u, 'Office lama', request()->ip());
        $id = self::s($u['id']) !== '' ? self::s($u['id']) : ('u-'.mb_strtolower($name, 'UTF-8'));

        return ['ok' => true, 'user' => [
            'id' => $id,
            'name' => self::s($u['name']),
            'username' => self::s($u['username']),
            'keterangan' => self::s($u['keterangan']),
            'email' => mb_strtolower(self::s($u['email'] ?? ''), 'UTF-8'),
            'noHp' => self::s($u['no_hp'] ?? ''),
            'modules' => $this->access->modules($u['id']),
            'adminModules' => $this->access->adminModules($u['id']),
            'token' => $this->sessions->create($u['id']),
        ]];
    }

    public function whoami(array $body): array
    {
        $u = $this->sessions->user(self::s($body['token'] ?? ''));
        if (! $u) {
            return ['ok' => false, 'error' => 'invalid_token'];
        }

        return ['ok' => true, 'user' => $this->access->profile($u)];
    }

    public function logout(array $body): array
    {
        $this->sessions->revoke(self::s($body['token'] ?? ''));

        return ['ok' => true];
    }

    public function changePin(array $body): array
    {
        // Legacy took {name, newPin} only, so anyone who knew a name could set that
        // account's PIN. The account now comes from the Office session (`sesi`).
        // Only that token counts: accepting a Bearer token here would skip the
        // current-PIN check of v1 `PUT /me/pin`.
        $u = $this->sessions->user(self::s($body['sesi'] ?? ''));
        if (! $u) {
            return ['ok' => false, 'error' => 'invalid_token'];
        }
        // `name` is optional and never selects the account; a different one is refused
        // so a caller does not change its own PIN while believing it changed another.
        $name = self::s($body['name'] ?? '');
        if ($name !== '' && mb_strtolower($name, 'UTF-8') !== mb_strtolower(self::s($u['name']), 'UTF-8')) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $next = self::s($body['newPin'] ?? '');
        // no weak PIN is a choice (owner, Des 2026): 1111 would keep "ganti PIN" asking
        if (! preg_match('/^\d{4,8}$/', $next) || PinWajibGanti::lemah($next)) {
            return ['ok' => false, 'error' => 'bad_pin'];
        }
        $this->users->updatePinById(self::s($u['id']), $next);
        // Every other login of this account ends; the session that asked stays.
        $this->logins->revoke(self::s($u['id']), keepSesi: self::s($body['sesi'] ?? ''), automation: false);
        app(PinWajibGanti::class)->hapus(self::s($u['id']));

        return ['ok' => true];
    }

    public function setUsername(array $body): array
    {
        $name = self::s($body['name'] ?? '');
        $pin = self::s($body['pin'] ?? '');
        if ($name === '' || $pin === '') {
            return ['ok' => false, 'error' => 'missing'];
        }
        $u = $this->access->userByCredentials($name, $pin);
        if (! $u) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->applyUsername(self::s($u['id']), trim(self::s($body['username'] ?? '')));
    }

    /** Shared by legacy setUsername and v1 PATCH /me/username (row chosen by the server). */
    public function applyUsername(string $userId, string $new): array
    {
        if ($new === '') {
            $this->users->updateUsername($userId, '');

            return ['ok' => true, 'username' => ''];
        }
        if (! self::usernameValid($new)) {
            return ['ok' => false, 'error' => 'bad_username'];
        }
        if ($this->identityClash($new, $userId)) {
            return ['ok' => false, 'error' => 'username_taken'];
        }
        $this->users->updateUsername($userId, $new);
        $this->access->forgetUser($userId);

        return ['ok' => true, 'username' => $new];
    }

    /** Self-service contact update: v1 PUT /me/contact (row chosen by the server). */
    public function applyContact(string $userId, mixed $email, mixed $noHp): array
    {
        $e = $email === null ? '' : mb_strtolower(self::s($email), 'UTF-8');
        $h = $noHp === null ? '' : self::s($noHp);
        if (strlen($h) > 32) {
            return ['ok' => false, 'error' => 'bad_no_hp'];
        }
        if ($e !== '') {
            if (! self::emailValid($e)) {
                return ['ok' => false, 'error' => 'bad_email'];
            }
            if ($du = $this->users->emailOwner($e, $userId)) {
                return ['ok' => false, 'error' => 'email_taken', 'takenBy' => self::s($du['name'])];
            }
        }
        $this->users->updateUser($userId, ['email' => $e, 'no_hp' => $h]);
        $this->access->forgetUser($userId);
        $fresh = $this->access->userById($userId);

        return ['ok' => true,
            'email' => mb_strtolower(self::s($fresh['email'] ?? $e), 'UTF-8'),
            'noHp' => self::s($fresh['no_hp'] ?? $h)];
    }

    public function sessionRefresh(array $body): array
    {
        $u = $this->officeSession($body);
        if (! $u) {
            return ['ok' => false, 'error' => 'invalid_token'];
        }
        // `userId` is optional and never selects the account.
        $id = self::s($body['userId'] ?? '');
        if ($id !== '' && $id !== self::s($u['id'])) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $p = $this->access->profile($u);
        unset($p['headDivisi']);

        return ['ok' => true, 'user' => $p];
    }

    // ------------------------------------------------------------ users (superadmin)

    public function userSummary(array $u, bool $withSecrets): array
    {
        $row = array_merge(self::hrJson($u), [
            'id' => self::s($u['id']),
            'name' => self::s($u['name']),
        ]);
        if ($withSecrets) {
            $row['pin'] = self::s($u['pin']);
        }

        return array_merge($row, [
            'active' => (int) $u['active'] === 1,
            'keterangan' => self::s($u['keterangan']),
            'noHp' => self::s($u['no_hp']),
            'email' => mb_strtolower(self::s($u['email'] ?? ''), 'UTF-8'),
            'talentaId' => self::s($u['talenta_id']),
            'username' => self::s($u['username']),
            'modules' => $this->access->modules($u['id']),
            'grants' => $this->access->rawGrants($u['id'], 1),
            'denies' => $this->access->rawGrants($u['id'], 0),
            'adminModules' => $this->access->adminModules($u['id']),
        ]);
    }

    public function listUsers(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->usersPayload(true);
    }

    public function usersPayload(bool $withSecrets): array
    {
        $users = array_map(fn ($u) => $this->userSummary($u, $withSecrets), $this->allUsers());

        return ['ok' => true, 'users' => $users, 'modules' => $this->access->activeModules()]
            + $this->rulePayload();
    }

    public function rulePayload(): array
    {
        return [
            'bawaan' => OfficeAccess::aturanBawaan(),
            'terbatas' => OfficeAccess::aturanTerbatas(),
            'adminBawaan' => OfficeAccess::aturanAdminBawaan(),
        ];
    }

    public function saveUser(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->saveUserCore($body);
    }

    /**
     * saveUser WITHOUT the gate. `pin` and `active` are ALWAYS written on update
     * (empty pin => '1111', missing active => active). Callers that do not hold
     * the old PIN must inject it (see rosterSaveUser).
     */
    public function saveUserCore(array $body): array
    {
        $name = self::s($body['name'] ?? '');
        $pin = self::s($body['pin'] ?? '');
        if ($pin === '') {
            $pin = '1111';
        }
        $ket = self::s($body['keterangan'] ?? '');
        $hp = self::s($body['noHp'] ?? '');
        $tid = self::s($body['talentaId'] ?? '');
        $emailPresent = array_key_exists('email', $body);
        $email = $emailPresent ? mb_strtolower(self::s($body['email']), 'UTF-8') : '';
        $active = (array_key_exists('active', $body) && $body['active'] === false) ? 0 : 1;
        if ($name === '') {
            return ['ok' => false, 'error' => 'missing_fields'];
        }
        $editId = self::s($body['id'] ?? '');

        if ($c = $this->identityClash($name, $editId)) {
            return ['ok' => false, 'error' => 'name_taken', 'takenBy' => self::s($c['name'])];
        }
        if ($tid !== '') {
            $d = $this->users->talentaOwner($tid, $editId);
            if ($d) {
                return ['ok' => false, 'error' => 'talenta_taken', 'takenBy' => self::s($d['name'])];
            }
        }
        if ($email !== '') {
            if (! self::emailValid($email)) {
                return ['ok' => false, 'error' => 'bad_email'];
            }
            if ($du = $this->users->emailOwner($email, $editId)) {
                return ['ok' => false, 'error' => 'email_taken', 'takenBy' => self::s($du['name'])];
            }
        }

        if ($editId !== '') {
            $columns = ['name' => $name, 'pin' => $pin, 'active' => $active,
                'keterangan' => $ket, 'no_hp' => $hp, 'talenta_id' => $tid];
            if ($emailPresent) {
                $columns['email'] = $email;
            }
            if (array_key_exists('username', $body)) {
                $un = trim(self::s($body['username']));
                if ($un !== '') {
                    if (! self::usernameValid($un)) {
                        return ['ok' => false, 'error' => 'bad_username'];
                    }
                    if ($du = $this->identityClash($un, $editId)) {
                        return ['ok' => false, 'error' => 'username_taken', 'takenBy' => self::s($du['name'])];
                    }
                }
                $columns['username'] = $un;
            }
            foreach (OfficeAccess::HR_COLUMNS as $key => $col) {
                if (! array_key_exists($key, $body)) {
                    continue;
                }
                $columns[$col] = self::hrValue($key, $body[$key]);
            }
            $this->access->forgetUser($editId);
            $before = $this->access->userById($editId);
            $n = $this->users->updateUser($editId, $columns);
            $this->access->forgetUser($editId);
            $this->revokeAfterWrite($before, $pin, $active === 1);
            if ($n === 0 && ! $this->access->userById($editId)) {
                return ['ok' => false, 'error' => 'not_found'];
            }
            $fresh = $this->access->userById($editId);

            return ['ok' => true, 'id' => $editId,
                'email' => mb_strtolower(self::s($fresh['email'] ?? ($columns['email'] ?? '')), 'UTF-8'),
                'noHp' => self::s($fresh['no_hp'] ?? $hp)];
        }

        // a new account keeps the username typed in "Tambah kru" (it was dropped before, Dec 2026)
        $un = trim(self::s($body['username'] ?? ''));
        if ($un !== '') {
            if (! self::usernameValid($un)) {
                return ['ok' => false, 'error' => 'bad_username'];
            }
            if ($du = $this->identityClash($un, '')) {
                return ['ok' => false, 'error' => 'username_taken', 'takenBy' => self::s($du['name'])];
            }
        }

        $base = 'u-'.preg_replace('/[^a-z0-9]+/', '', mb_strtolower($name, 'UTF-8'));
        if ($base === 'u-') {
            $base = 'u-user';
        }
        $id = $base;
        $n = 2;
        // A deleted employee's id still opens their pay slips, so it stays taken.
        while ($this->access->userById($id) || $this->users->idDiarsipkan($id)) {
            $this->access->forgetUser($id);
            $id = $base.$n++;
        }
        $this->access->forgetUser($id);
        $columns = ['id' => $id, 'name' => $name, 'pin' => $pin, 'active' => $active,
            'keterangan' => $ket, 'no_hp' => $hp, 'talenta_id' => $tid, 'email' => $email];
        if ($un !== '') {
            $columns['username'] = $un;
        }
        foreach (OfficeAccess::HR_COLUMNS as $key => $col) {
            $columns[$col] = array_key_exists($key, $body) ? self::hrValue($key, $body[$key]) : '';
        }
        $this->users->insertUser($columns);
        $fresh = $this->access->userById($id);

        return ['ok' => true, 'id' => $id,
            'email' => mb_strtolower(self::s($fresh['email'] ?? $email), 'UTF-8'),
            'noHp' => self::s($fresh['no_hp'] ?? $hp)];
    }

    public function saveUsers(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->saveUsersCore(is_array($body['users'] ?? null) ? $body['users'] : []);
    }

    /** Bulk saveUser WITHOUT the callerName+callerPin gate (v1 route already holds it). */
    public function saveUsersCore(array $rows): array
    {
        if (! count($rows)) {
            return ['ok' => false, 'error' => 'empty'];
        }
        if (count($rows) > 500) {
            return ['ok' => false, 'error' => 'too_many'];
        }
        $out = [];
        $ok = 0;
        $fail = 0;
        foreach ($rows as $r) {
            $r = (array) $r;
            $baris = (int) ($r['_baris'] ?? 0);
            unset($r['_baris']);
            $h = $this->saveUserCore($r);
            if (! empty($h['ok'])) {
                $ok++;
            } else {
                $fail++;
                $out[] = ['baris' => $baris, 'nama' => self::s($r['name'] ?? ''),
                    'error' => $h['error'] ?? 'gagal', 'takenBy' => $h['takenBy'] ?? ''];
            }
        }

        return ['ok' => true, 'sukses' => $ok, 'gagal' => $fail, 'baris' => $out];
    }

    public function deleteUser(array $body): array
    {
        $caller = $this->superadmin($body);
        if (! $caller) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->deleteUserCore(self::s($body['id'] ?? ''), self::s($caller['id']), false);
    }

    /**
     * Permanent delete of a DEACTIVATED account (+ its grants and admins, so a
     * reused id never inherits them). $protectSuperadmin: roster managers may
     * not delete a superadmin.
     */
    public function deleteUserCore(string $id, string $callerId, bool $protectSuperadmin): array
    {
        if ($protectSuperadmin && $id === '') {
            return ['ok' => false, 'error' => 'missing_fields'];
        }
        if ($id !== '' && $callerId === $id && ! $protectSuperadmin) {
            return ['ok' => false, 'error' => 'cannot_delete_self'];
        }
        $u = $this->access->userById($id);
        if (! $u) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ($protectSuperadmin) {
            if ($callerId === $id) {
                return ['ok' => false, 'error' => 'cannot_delete_self'];
            }
            if ($this->access->isSuperadmin($id)) {
                return ['ok' => false, 'error' => 'cannot_delete_admin'];
            }
        }
        if (! ((int) $u['active'] === 0)) {
            return ['ok' => false, 'error' => 'must_deactivate_first'];
        }
        // On core the kepala_divisi FK refuses the delete (#2); say so instead of failing.
        if ($this->users instanceof CoreAccountRepository && ($div = $this->users->kepalaDivisiOf($id))) {
            return ['ok' => false, 'error' => 'is_kepala_divisi', 'divisi' => $div];
        }
        // First: ids are built from the name, so a new account can reuse this one
        // (unless HRIS archived it; see saveUserCore).
        HrisKaryawanArsip::catat($id, self::s($u['name'] ?? ''), self::s($this->access->userById($callerId)['name'] ?? $callerId));
        $this->logins->revoke($id);
        $this->users->deleteUserCascade($id);
        $this->access->forgetUser($id);

        return $protectSuperadmin
            ? ['ok' => true, 'id' => $id, 'nama' => $u['name'] ?? '']
            : ['ok' => true];
    }

    // ------------------------------------------------------------ roster managers

    public function rosterSaveUser(array $body): array
    {
        if (! $this->rosterManager($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->rosterSaveUserCore($body);
    }

    /** Whitelisted identity columns only; keeps the OLD pin and (unless sent) active. */
    public function rosterSaveUserCore(array $body): array
    {
        $clean = [];
        foreach (array_merge(['id', 'name', 'keterangan', 'noHp', 'email', 'talentaId', 'active'], array_keys(OfficeAccess::HR_COLUMNS)) as $k) {
            if (array_key_exists($k, $body)) {
                $clean[$k] = $body[$k];
            }
        }
        $editId = self::s($clean['id'] ?? '');
        if ($editId !== '') {
            $old = $this->access->userById($editId);
            if (! $old) {
                return ['ok' => false, 'error' => 'not_found'];
            }
            $clean['pin'] = self::s($old['pin']);
            if (! array_key_exists('active', $clean)) {
                $clean['active'] = (int) $old['active'] === 1;
            }
        }

        return $this->saveUserCore($clean);
    }

    public function rosterSetActive(array $body): array
    {
        $caller = $this->rosterManager($body);
        if (! $caller) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->setActiveCore(self::s($caller['id']), self::s($body['id'] ?? ''),
            ! (array_key_exists('active', $body) && $body['active'] === false));
    }

    /**
     * After an admin write of `pin` / `active`. Switching an account off or back on
     * ends all its logins; a changed PIN ends them but leaves machine tokens.
     *
     * @param  array<string,mixed>|null  $before  the user row before the write (null: new account)
     */
    private function revokeAfterWrite(?array $before, string $pin, bool $active): void
    {
        if (! $before) {
            return;
        }
        $id = self::s($before['id'] ?? '');
        if (! $active || (int) $before['active'] !== 1) {
            $this->logins->revoke($id);
        } elseif (self::s($before['pin'] ?? '') !== self::s($pin)) {
            $this->logins->revoke($id, automation: false);
        }
    }

    public function setActiveCore(string $callerId, string $id, bool $active): array
    {
        if ($id === '') {
            return ['ok' => false, 'error' => 'missing_fields'];
        }
        $this->access->forgetUser($id);
        $before = $this->access->userById($id);
        if (! $before) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        if (! $active && $callerId === $id) {
            return ['ok' => false, 'error' => 'cannot_deactivate_self'];
        }
        if (! $active && $this->access->isSuperadmin($id)) {
            return ['ok' => false, 'error' => 'cannot_deactivate_admin'];
        }
        $this->users->setActive($id, $active);
        $this->access->forgetUser($id);
        // Also on reactivation: the account may have been switched off by a writer
        // that does not revoke (the old Office PHP).
        $this->revokeAfterWrite($before, (string) $before['pin'], $active);

        return ['ok' => true, 'id' => $id, 'active' => $active];
    }

    public function rosterDeleteUser(array $body): array
    {
        $caller = $this->rosterManager($body);
        if (! $caller) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->deleteUserCore(self::s($body['id'] ?? ''), self::s($caller['id']), true);
    }

    // ------------------------------------------------------------ modules registry

    public function listModules(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return ['ok' => true, 'modules' => $this->modulesList(($body['all'] ?? null) === true)] + $this->rulePayload();
    }

    public function modulesList(bool $all): array
    {
        return $this->users->moduleRows($all);
    }

    /** Adds NEW keys only; never overwrites label/active, never deletes. */
    public function syncModules(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->syncModulesCore(is_array($body['modules'] ?? null) ? $body['modules'] : []);
    }

    /** syncModules WITHOUT the callerName+callerPin gate (v1 route already holds it). */
    public function syncModulesCore(array $incoming): array
    {
        $urut = $this->users->maxModuleUrut();
        $added = [];
        foreach ($incoming as $m) {
            $m = (array) $m;
            $key = self::s($m['key'] ?? '');
            if ($key === '' || $this->users->moduleExists($key)) {
                continue;
            }
            $label = self::s($m['label'] ?? '') ?: $key;
            $urut += 10;
            $this->users->insertModule($key, $label, $urut);
            $added[] = $key;
        }

        return ['ok' => true, 'added' => $added];
    }

    public function saveModule(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->saveModuleCore(self::s($body['key'] ?? ''),
            isset($body['label']) ? $body['label'] : null,
            isset($body['active']) ? $body['active'] : null);
    }

    /** saveModule WITHOUT the callerName+callerPin gate. null = field not sent (legacy `isset`). */
    public function saveModuleCore(string $key, mixed $label, mixed $active): array
    {
        if ($key === '') {
            return ['ok' => false, 'error' => 'missing_key'];
        }
        if (! $this->users->moduleExists($key)) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ($label !== null) {
            $this->users->updateModuleLabel($key, self::s($label));
        }
        if ($active !== null) {
            $this->users->updateModuleActive($key, self::truthy($active));
        }

        return ['ok' => true];
    }

    public function setAdmin(array $body): array
    {
        $caller = $this->superadmin($body);
        if (! $caller) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $userId = self::s($body['userId'] ?? '');
        $module = self::s($body['module'] ?? '');
        if ($userId === '' || $module === '') {
            return ['ok' => false, 'error' => 'missing_fields'];
        }
        $grant = self::truthy($body['access'] ?? null);
        if ($module === '*' && ! $grant && self::s($caller['id']) === $userId) {
            if ($this->users->countSuperadmins() <= 1) {
                return ['ok' => false, 'error' => 'last_superadmin'];
            }
        }
        if ($grant) {
            $this->users->grantAdmin($userId, $module);
        } else {
            $this->users->revokeAdmin($userId, $module);
        }
        $this->access->forgetUser($userId);

        return ['ok' => true];
    }

    /**
     * setAdmin WITHOUT the callerName+callerPin gate (the v1 caller is the
     * Sanctum user, already authorised by the route). Same guard, same write.
     */
    public function setAdminCore(string $callerId, string $userId, string $module, bool $grant): array
    {
        if ($userId === '' || $module === '') {
            return ['ok' => false, 'error' => 'missing_fields'];
        }
        if ($module === '*' && ! $grant && $callerId === $userId) {
            if ($this->users->countSuperadmins() <= 1) {
                return ['ok' => false, 'error' => 'last_superadmin'];
            }
        }
        if ($grant) {
            $this->users->grantAdmin($userId, $module);
        } else {
            $this->users->revokeAdmin($userId, $module);
        }
        $this->access->forgetUser($userId);

        return ['ok' => true];
    }

    public function listAccess(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $users = [];
        foreach ($this->allUsers() as $u) {
            $users[] = [
                'id' => self::s($u['id']),
                'name' => self::s($u['name']),
                'keterangan' => self::s($u['keterangan']),
                'active' => (int) $u['active'] === 1,
                'modules' => $this->access->modules($u['id']),
                'adminModules' => $this->access->adminModules($u['id']),
            ];
        }

        return ['ok' => true, 'users' => $users, 'modules' => $this->access->activeModules()] + $this->rulePayload();
    }

    public function setModuleAccess(array $body): array
    {
        $caller = $this->superadmin($body);
        if (! $caller) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->setModuleAccessCore(self::s($caller['id']), self::s($body['userId'] ?? ''),
            self::s($body['module'] ?? ''), self::truthy($body['access'] ?? null));
    }

    public function setModuleAccessCore(string $callerId, string $userId, string $module, bool $access): array
    {
        if ($userId === '' || $module === '') {
            return ['ok' => false, 'error' => 'missing_fields'];
        }
        $this->users->upsertGrant($userId, $module, $access, $callerId);
        $this->access->forgetUser($userId);

        return ['ok' => true];
    }

    /**
     * aksi_investor_akun (legacy, 6 Oct 2026): the Office account of an investor
     * recorded in Finance → Brankas, so they can open Investor Compass. Gate
     * (admin of investor|brankas|finance, or superadmin) is the caller's job.
     *
     *   {userId}             -> LINK an existing account
     *   {name, noHp?, pin}   -> CREATE a new one (keterangan 'Investor', active)
     *
     * Both end with grant `investor` = 1 and return {id, name}. On purpose:
     *  - a linked account is NOT changed in any column (not name, PIN or active) —
     *    linking a staff member who also invests must not rewrite their PIN;
     *  - nothing is ever revoked (unlinking in Brankas leaves access to Kelola Akses);
     *  - never module admin: an investor reads, does not manage;
     *  - the PIN is required, 4–6 digits: saveUserCore's '1111' fallback is no
     *    option for an account that sees capital figures.
     */
    public function investorAccountCore(string $callerId, array $body): array
    {
        $userId = self::s($body['userId'] ?? '');
        if ($userId !== '') {
            $u = $this->access->userById($userId);
            if (! $u) {
                return ['ok' => false, 'error' => 'not_found'];
            }
            $nama = self::s($u['name'] ?? '');
        } else {
            $nama = self::s($body['name'] ?? '');
            $pin = self::s($body['pin'] ?? '');
            if ($nama === '') {
                return ['ok' => false, 'error' => 'missing_fields'];
            }
            if (! preg_match('/^\d{4,6}$/', $pin)) {
                return ['ok' => false, 'error' => 'bad_pin'];
            }
            $r = $this->saveUserCore(['name' => $nama, 'pin' => $pin, 'keterangan' => 'Investor',
                'noHp' => self::s($body['noHp'] ?? ''), 'active' => true]);
            if (empty($r['ok'])) {
                return $r; // name_taken etc. as they are
            }
            $userId = self::s($r['id']);
        }
        $this->users->upsertGrant($userId, 'investor', true, $callerId);
        $this->access->forgetUser($userId);

        return ['ok' => true, 'id' => $userId, 'name' => $nama];
    }

    // ------------------------------------------------------------ rosters

    public function listModuleMembers(array $body): array
    {
        $module = self::s($body['module'] ?? '');
        if (! $this->moduleAdminByPin($body, $module)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return ['ok' => true, 'members' => $this->moduleMembers($module, false)];
    }

    public function listModuleRoster(array $body): array
    {
        $caller = $this->officeSession($body);
        if (! $caller) {
            return ['ok' => false, 'error' => 'invalid_token'];
        }
        $module = self::s($body['module'] ?? '');
        if ($module === '') {
            return ['ok' => false, 'error' => 'missing_module'];
        }
        $viewer = self::s($caller['id']);

        return ['ok' => true, 'members' => $this->moduleMembers($module, true, $viewer)]
            + $this->rosterFlags($viewer);
    }

    /**
     * Who may see crew personal data in a roster (LM-SEC-005 stage 2, owner decision
     * 2026-12-02). Every Office page reads the roster but nearly all need only name +
     * division. Phone, Talenta Employee ID, e-mail and the six HR columns are for the
     * people who manage the crew:
     *   hr: superadmin, admin of `jadwal` (covers Tim HRD), admin of `hr`, member of `hr`
     *       -> noHp + email + talentaId + HR columns
     *   hp: the above + members of `marketing` (their PIC dropdown uses the phone) and `bd` (WhatsApp recap button)
     *       -> noHp only
     * The viewer's OWN row is always complete. Everything else is blanked with '' (the
     * keys stay, so pages reading `u.noHp || ''` keep their shape).
     *
     * @return array{hr: bool, hp: bool}
     */
    public function rosterAccess(string $viewerId): array
    {
        $mods = $this->access->modules($viewerId);
        $hr = $this->access->isModuleAdmin($viewerId, 'jadwal')
            || $this->access->isModuleAdmin($viewerId, 'hr')
            || in_array('hr', $mods, true);

        return ['hr' => $hr, 'hp' => $hr || in_array('marketing', $mods, true) || in_array('bd', $mods, true)];
    }

    /** hrTerlihat/hpTerlihat: lets a page tell "really empty" from "hidden from you". */
    private function rosterFlags(string $viewerId): array
    {
        $a = $this->rosterAccess($viewerId);

        return ['hrTerlihat' => $a['hr'], 'hpTerlihat' => $a['hp']];
    }

    /**
     * Blank the personal columns of roster-shaped rows ({id, noHp, email, talentaId, HR columns, ...})
     * the way rosterAccess() says $viewerId may not see them. Public for the v1 routes that
     * serve a roster outside this module (GET /jadwal/roster).
     */
    public function restrictRoster(array $rows, string $viewerId): array
    {
        $a = $this->rosterAccess($viewerId);
        if ($a['hr']) {
            return $rows;
        }
        $hrKeys = array_keys(OfficeAccess::HR_COLUMNS);
        foreach ($rows as $i => $r) {
            if (self::s($r['id'] ?? '') === $viewerId) {
                continue;
            }
            if (! $a['hp']) {
                $rows[$i]['noHp'] = '';
            }
            $rows[$i]['email'] = '';
            $rows[$i]['talentaId'] = '';
            foreach ($hrKeys as $k) {
                $rows[$i][$k] = '';
            }
        }

        return $rows;
    }

    /** $viewerId null = internal caller (unrestricted); a string = apply the rules above. */
    public function moduleMembers(string $module, bool $withAdminFlag, ?string $viewerId = null): array
    {
        $out = [];
        foreach ($this->allUsers() as $u) {
            if (! in_array($module, $this->access->modules($u['id']), true)) {
                continue;
            }
            $row = array_merge(self::hrJson($u), [
                'id' => self::s($u['id']),
                'name' => self::s($u['name']),
                'keterangan' => self::s($u['keterangan']),
                'noHp' => self::s($u['no_hp']),
                'email' => mb_strtolower(self::s($u['email'] ?? ''), 'UTF-8'),
                'talentaId' => self::s($u['talenta_id']),
                'username' => self::s($u['username']),
                'active' => (int) $u['active'] === 1,
            ]);
            if ($withAdminFlag) {
                $row['isModuleAdmin'] = $this->access->isModuleAdmin($u['id'], $module);
            }
            $out[] = $row;
        }

        return $viewerId === null ? $out : $this->restrictRoster($out, $viewerId);
    }

    public function listDivisiRoster(array $body): array
    {
        $caller = $this->officeSession($body);
        if (! $caller) {
            return ['ok' => false, 'error' => 'invalid_token'];
        }
        $viewer = self::s($caller['id']);

        return ['ok' => true, 'members' => $this->divisiRoster($viewer)] + $this->rosterFlags($viewer);
    }

    /**
     * Owner of the Office session token in `sesi`, or null. The legacy rosters and
     * sessionRefresh answered anyone; they carry phone numbers, HR columns and access
     * profiles. Only the legacy token counts here: new apps use the v1 routes.
     */
    private function officeSession(array $body): ?array
    {
        return $this->sessions->user(self::s($body['sesi'] ?? ''));
    }

    /** All users + Tim + HR columns, never the PIN. $viewerId null = internal (unrestricted). */
    public function divisiRoster(?string $viewerId = null): array
    {
        $out = [];
        foreach ($this->allUsers() as $u) {
            $out[] = array_merge(self::hrJson($u), [
                'id' => self::s($u['id']),
                'name' => self::s($u['name']),
                'keterangan' => self::s($u['keterangan']),
                'noHp' => self::s($u['no_hp']),
                'email' => mb_strtolower(self::s($u['email'] ?? ''), 'UTF-8'),
                'talentaId' => self::s($u['talenta_id']),
                'active' => (int) $u['active'] === 1,
            ]);
        }

        return $viewerId === null ? $out : $this->restrictRoster($out, $viewerId);
    }

    // ------------------------------------------------------------ one-time import (idempotent)

    public function import(array $body): array
    {
        if (! $this->superadmin($body)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        return $this->importCore($body);
    }

    /** import WITHOUT the callerName+callerPin gate. Idempotent, upserts users/modules/grants. */
    public function importCore(array $body): array
    {
        $n = ['users' => 0, 'modules' => 0, 'grants' => 0, 'admins' => 0];
        $bool = function ($v, $default = true) {
            if ($v === null || $v === '') {
                return $default;
            }
            if (is_bool($v)) {
                return $v;
            }
            $t = strtoupper(trim((string) $v));

            return ! in_array($t, ['FALSE', '0', 'NO', 'TIDAK'], true);
        };
        foreach (is_array($body['users'] ?? null) ? $body['users'] : [] as $u) {
            $u = (array) $u;
            $id = self::s($u['id'] ?? '');
            $nm = self::s($u['name'] ?? '');
            if ($id === '' || $nm === '') {
                continue;
            }
            $pin = self::s($u['pin'] ?? '') !== '' ? self::s($u['pin']) : '1111';
            $active = $bool($u['active'] ?? null);
            $this->access->forgetUser($id);
            $before = $this->access->userById($id);
            if (! $before && $this->users->idDiarsipkan($id)) {
                continue; // deleted employee: an import must not bring the id back
            }
            $this->users->upsertImportUser($id, $nm, $pin, $active,
                self::s($u['keterangan'] ?? ''), self::s($u['talentaId'] ?? ''));
            $this->access->forgetUser($id);
            $this->revokeAfterWrite($before, $pin, $active);
            $n['users']++;
        }
        foreach (is_array($body['modules'] ?? null) ? $body['modules'] : [] as $m) {
            $m = (array) $m;
            $k = self::s($m['key'] ?? '');
            if ($k === '') {
                continue;
            }
            $this->users->upsertImportModule($k,
                self::s($m['label'] ?? '') !== '' ? self::s($m['label']) : $k, $bool($m['active'] ?? null));
            $n['modules']++;
        }
        foreach (is_array($body['grants'] ?? null) ? $body['grants'] : [] as $g) {
            $g = (array) $g;
            $u = self::s($g['userId'] ?? '');
            $m = self::s($g['module'] ?? '');
            if ($u === '' || $m === '') {
                continue;
            }
            $this->users->upsertImportGrant($u, $m, $bool($g['access'] ?? null), self::s($g['grantedBy'] ?? 'import'));
            $n['grants']++;
        }
        foreach (is_array($body['admins'] ?? null) ? $body['admins'] : [] as $a) {
            $a = (array) $a;
            $u = self::s($a['userId'] ?? '');
            $m = self::s($a['module'] ?? '');
            if ($u === '' || $m === '') {
                continue;
            }
            $this->users->grantAdmin($u, $m);
            $n['admins']++;
        }

        return ['ok' => true, 'diproses' => $n];
    }

    /** Seed three superadmins ONLY when `users` is completely empty (fresh install). */
    public function seedIfEmpty(): bool
    {
        if ($this->users->userCount() > 0) {
            return false;
        }
        foreach ([['u-admin', 'Admin'], ['u-howandi', 'Howandi'], ['u-wandi', 'Wandi']] as [$id, $name]) {
            $this->users->insertIgnoreUser($id, $name);
            $this->users->insertIgnoreGrant($id, '*', 1, 'seed');
            $this->users->grantAdmin($id, '*');
        }
        $this->users->insertIgnoreGrant('u-wandi', 'howandi_life', 0, 'seed');

        return true;
    }

    // ------------------------------------------------------------ diagnostics

    public function ping(): array
    {
        return ['pong' => true, 'backend' => 'laravel', 'env' => Modules::envLabel(),
            'db' => Modules::databaseName('account'), 'ts' => gmdate('c')];
    }

    public function stats(): array
    {
        $out = ['backend' => 'laravel', 'env' => Modules::envLabel(), 'db' => Modules::databaseName('account')];
        foreach (['users', 'modules', 'grants', 'admins'] as $t) {
            $out[$t] = $this->users->countTable($t);
        }
        $out['superadmin'] = $this->users->countSuperadmins();
        $out['ts'] = gmdate('c');

        return $out;
    }
}
