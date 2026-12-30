<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Account\Services\PinWajibGanti;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisWajah;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;

/**
 * HRIS logins for Pekerja Harian (DW), issue #427 phase 1.
 *
 * A DW login is NOT an Office User: it lives only in hris_dw_akun, so the old
 * Office (which reads the shared `users` table) can never list it. It holds no
 * module, is never a Karyawan, and signs in on the normal HRIS login with phone
 * + PIN (AuthController falls back here when no staff User matches).
 *
 * Login scheme: a new account starts with the DW's normalised phone (08…, unique
 * per DW because dw_pekerja.no_hp is UNIQUE), or `dw.<dwId>` when the phone is
 * empty. At first login the DW picks a username, which replaces `login`; phone
 * and name keep working. The PIN
 * is random, six digits, stored as a bcrypt hash and returned only by the call
 * that sets it. `aktif` is true exactly while the DW status is AKTIF; it is
 * enforced at login and on every DW request (see AppServiceProvider), so a
 * change made in the old Office takes effect at once without a hook or a job.
 * Setting it off, or resetting the PIN, revokes the DW's tokens.
 */
final class HrisDwAkunService
{
    public function __construct(
        private readonly DwService $dw,
        private readonly HrisAuditService $audit,
        private readonly HrisDwKehadiranService $kehadiran,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    public static function pinBaru(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** HRD gate shared by every HRIS DW-account endpoint (the DW module's own HRD rule). */
    public function assertHrd(array $me, string $apa): void
    {
        $this->dw->assertHrd($me, $apa);
    }

    private function pekerja(string $dwId): array
    {
        $p = $this->dw->pekerjaById(self::s($dwId));
        if (! $p) {
            throw new HrisError('not_found', 'Pekerja harian tidak ditemukan.', 404);
        }

        return $p;
    }

    private static function aktif(array $p): bool
    {
        return strtoupper(self::s($p['status'] ?? '')) === 'AKTIF';
    }

    /** The login a DW gets: normalised phone, else `dw.<dwId>`. */
    private static function loginUntuk(array $p): string
    {
        $hp = DwService::hpNormal($p['no_hp'] ?? '');

        return $hp !== '' ? $hp : 'dw.'.strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', self::s($p['id'] ?? '')));
    }

    // ------------------------------------------------------------------ auth

    /**
     * Username, phone (any usual spelling), name or `dw.<id>` + PIN. Null for every failure
     * (unknown login, wrong PIN, inactive, DW no longer AKTIF): the caller must
     * answer them all with the same message. A bcrypt check always runs so the
     * timing does not tell a DW phone from an unknown one.
     */
    public function masuk(string $login, string $pin): ?HrisDwAkun
    {
        $login = mb_strtolower(self::s($login), 'UTF-8');
        // Only something that looks like a number is a phone: "rani88" is a username.
        $hp = preg_match('/^[+\d\s().-]+$/', $login) === 1 ? DwService::hpNormal($login) : '';
        $akun = HrisDwAkun::query()->whereIn('login', array_values(array_unique(array_filter([$login, $hp]))))->first()
            ?? $this->akunDariHp($hp)
            ?? $this->akunDariNama($login);
        $cocok = Hash::check(self::s($pin), $akun?->pin_hash ?? self::hashPalsu());
        if (! $akun || ! $cocok || ! $akun->aktif || ! $this->dwMasihAktif((string) $akun->dw_id)) {
            return null;
        }

        return $akun;
    }

    /** The username of a DW: the name in lowercase, letters and digits only. */
    public static function namaPengguna(string $nama): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($nama, 'UTF-8'));
    }

    /**
     * The account whose DW name is the typed username. Two DW with the same
     * name match nothing: they sign in with their phone number.
     */
    private function akunDariNama(string $login): ?HrisDwAkun
    {
        $cari = self::namaPengguna($login);
        if ($cari === '') {
            return null;
        }
        $cocok = [];
        foreach (HrisDwAkun::query()->where('aktif', true)->get() as $akun) {
            $p = $this->dw->pekerjaById((string) $akun->dw_id) ?: [];
            if (self::namaPengguna(self::s($p['nama'] ?? '')) === $cari) {
                $cocok[] = $akun;
            }
        }

        return count($cocok) === 1 ? $cocok[0] : null;
    }

    /** A DW who picked a username still signs in with their phone number. */
    private function akunDariHp(string $hp): ?HrisDwAkun
    {
        if ($hp === '') {
            return null;
        }
        foreach (HrisDwAkun::query()->where('aktif', true)->get() as $akun) {
            $p = $this->dw->pekerjaById((string) $akun->dw_id) ?: [];
            if (DwService::hpNormal($p['no_hp'] ?? '') === $hp) {
                return $akun;
            }
        }

        return null;
    }

    /**
     * Put the username a DW picked on their login (the caller saves). It may not
     * be anyone else's login or name, staff included, because staff are matched
     * first and a DW name is a way in too.
     */
    public function pasangUsername(HrisDwAkun $akun, string $username): void
    {
        $u = mb_strtolower(self::s($username), 'UTF-8');
        if (preg_match('/^(?=.*[a-z])[a-z0-9._-]{3,30}$/', $u) !== 1 || str_starts_with($u, 'dw.')) {
            throw new HrisError('bad_username', 'Username 3 sampai 30 karakter: huruf, angka, titik, garis, tanpa spasi.', 422);
        }
        if ($u === (string) $akun->login) {
            return;
        }
        $dipakai = app(AccountRepository::class)->identityClash($u, '') !== null
            || HrisDwAkun::query()->where('login', $u)->where('dw_id', '!=', $akun->dw_id)->exists();
        if (! $dipakai) {
            foreach (HrisDwAkun::query()->where('dw_id', '!=', $akun->dw_id)->get() as $lain) {
                $p = $this->dw->pekerjaById((string) $lain->dw_id) ?: [];
                if (self::namaPengguna(self::s($p['nama'] ?? '')) === self::namaPengguna($u)) {
                    $dipakai = true;
                    break;
                }
            }
        }
        if ($dipakai) {
            throw new HrisError('username_taken', 'Username itu sudah dipakai. Pilih yang lain.', 422);
        }
        $this->audit->record($u, 'dw_akun_username', 'hris_dw_akun', (string) $akun->dw_id, []);
        $akun->login = $u;
    }

    private static function hashPalsu(): string
    {
        static $h = null;

        return $h ??= Hash::make('tidak-ada-akun');
    }

    /** DW status is the truth; the DW module stays the owner of "who is active". */
    public function dwMasihAktif(string $dwId): bool
    {
        $p = $this->dw->pekerjaById($dwId);

        return $p !== null && self::aktif($p);
    }

    /**
     * A User-shaped row for the `dw:<dwId>` principal (see OfficeAccess::userById):
     * name from the DW data, no PIN, no module, never admin.
     *
     * @return array<string,mixed>|null
     */
    public function barisPrincipal(string $principalId): ?array
    {
        $dwId = HrisDwAkun::dwIdDari($principalId);
        $akun = $dwId === null ? null : HrisDwAkun::query()->where('dw_id', $dwId)->first();
        if (! $akun) {
            return null;
        }
        $p = $this->dw->pekerjaById((string) $akun->dw_id);

        return ['id' => $principalId, 'name' => self::s($p['nama'] ?? '') ?: (string) $akun->dw_id, 'pin' => '',
            'active' => $akun->aktif ? 1 : 0, 'keterangan' => 'DW', 'no_hp' => self::s($p['no_hp'] ?? ''),
            'talenta_id' => '', 'username' => (string) $akun->login, 'email' => ''];
    }

    // ------------------------------------------------------------------ reads

    /**
     * What HRIS shows for one DW: no PIN, ever.
     *
     * @return array{ada:bool,status:string,principal_id:?string,login:?string,aktif:bool,wajah_terdaftar:bool}
     */
    public function status(string $dwId): array
    {
        $a = HrisDwAkun::query()->where('dw_id', $dwId)->first();
        if (! $a) {
            return ['ada' => false, 'status' => 'BELUM_ADA', 'principal_id' => null, 'login' => null,
                'aktif' => false, 'wajah_terdaftar' => false];
        }
        $pid = HrisDwAkun::principalId($dwId);

        return ['ada' => true, 'status' => $a->aktif ? 'AKTIF' : 'NONAKTIF', 'principal_id' => $pid,
            'login' => (string) $a->login, 'aktif' => (bool) $a->aktif,
            'wajah_terdaftar' => HrisWajah::query()->where('user_id', $pid)->where('status', 'AKTIF')->exists()];
    }

    /**
     * Account state of every DW that has a login, for the Karyawan DW list
     * (one query for all, never per row).
     *
     * @return array<string,array{ada:bool,status:string}> dw_id => state
     */
    public function ringkasan(): array
    {
        $out = [];
        foreach (HrisDwAkun::query()->get(['dw_id', 'aktif']) as $a) {
            $out[(string) $a->dw_id] = ['ada' => true, 'status' => $a->aktif ? 'AKTIF' : 'NONAKTIF'];
        }

        return $out;
    }

    /** Active DW (dw_pekerja.status AKTIF) that have no login yet. @return array<int,array<string,mixed>> */
    public function tanpaAkun(): array
    {
        $ada = HrisDwAkun::query()->pluck('dw_id')->flip();
        $out = [];
        foreach ($this->dw->listWorkers(['status' => 'AKTIF'], true) as $p) {
            $id = self::s($p['id'] ?? '');
            if ($id !== '' && ! isset($ada[$id])) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /** The planned login of a DW, without creating anything (for --dry-run). */
    public function rencanaLogin(string $dwId): string
    {
        return self::loginUntuk($this->pekerja($dwId));
    }

    // ------------------------------------------------------------------ writes

    /**
     * Create the login, or reset its PIN when it exists. Returns the PIN once.
     *
     * @return array{baru:bool,principal_id:string,login:string,pin:string,aktif:bool}
     */
    public function siapkan(string $dwId, string $by): array
    {
        $p = $this->pekerja($dwId);
        $a = HrisDwAkun::query()->where('dw_id', $dwId)->first();

        return $a ? $this->resetPin($a, $by) : $this->buat($p, $by);
    }

    /** Create only; null when the DW already has a login (idempotent bulk use). */
    public function buatBilaBelumAda(string $dwId, string $by): ?array
    {
        if (HrisDwAkun::query()->where('dw_id', $dwId)->exists()) {
            return null;
        }

        return $this->buat($this->pekerja($dwId), $by);
    }

    private function buat(array $p, string $by): array
    {
        $dwId = self::s($p['id']);
        $login = self::loginUntuk($p);
        $pin = self::pinBaru();
        $aktif = self::aktif($p);
        try {
            HrisDwAkun::query()->create(['dw_id' => $dwId, 'login' => $login, 'pin_hash' => Hash::make($pin),
                'aktif' => $aktif, 'dibuat_oleh' => mb_substr($by, 0, 120)]);
        } catch (QueryException) {
            throw new HrisError('akun_sudah_ada', 'Akun DW ini sudah ada atau nomornya dipakai akun lain. Muat ulang.', 409);
        }
        $this->audit->record($by, 'dw_akun_dibuat', 'hris_dw_akun', $dwId, ['login' => $login]);
        // HR hands this PIN over: the DW chooses an own PIN at first login.
        app(PinWajibGanti::class)->tandai(HrisDwAkun::principalId($dwId));

        return ['baru' => true, 'principal_id' => HrisDwAkun::principalId($dwId), 'login' => $login, 'pin' => $pin, 'aktif' => $aktif];
    }

    private function resetPin(HrisDwAkun $a, string $by): array
    {
        $pin = self::pinBaru();
        $a->pin_hash = Hash::make($pin);
        $a->save();
        $a->tokens()->delete();
        $this->audit->record($by, 'dw_akun_reset_pin', 'hris_dw_akun', (string) $a->dw_id, []);
        app(PinWajibGanti::class)->tandai(HrisDwAkun::principalId((string) $a->dw_id));

        return ['baru' => false, 'principal_id' => HrisDwAkun::principalId((string) $a->dw_id), 'login' => (string) $a->login,
            'pin' => $pin, 'aktif' => (bool) $a->aktif];
    }

    /**
     * Keep `aktif` in line with the DW status (AKTIF = on, anything else off) and
     * revoke the tokens when it goes off. Nothing happens for a DW without a login.
     */
    public function ikutiStatus(string $dwId, string $status): void
    {
        $a = HrisDwAkun::query()->where('dw_id', $dwId)->first();
        if ($a) {
            $this->setAktif($a, strtoupper(self::s($status)) === 'AKTIF');
        }
    }

    /** DW deleted (or the DW wipe with workers): the login is switched off, never removed. */
    public function nonaktifkan(string $dwId): void
    {
        $this->ikutiStatus($dwId, 'NONAKTIF');
    }

    public function nonaktifkanSemua(): void
    {
        foreach (HrisDwAkun::query()->where('aktif', true)->get() as $a) {
            $this->setAktif($a, false);
        }
    }

    private function setAktif(HrisDwAkun $a, bool $aktif): void
    {
        if ($a->aktif === $aktif) {
            return;
        }
        $a->aktif = $aktif;
        $a->save();
        if (! $aktif) {
            $a->tokens()->delete();
        }
    }

    /**
     * Make every login's `aktif` follow its DW's status (status sync only: it
     * never creates a login or a PIN).
     *
     * @return array<int,array{dw_id:string,dari:string,ke:string}>
     */
    public function selaraskan(bool $terapkan): array
    {
        $out = [];
        foreach (HrisDwAkun::query()->get() as $a) {
            $p = $this->dw->pekerjaById((string) $a->dw_id);
            $mau = $p ? self::aktif($p) : false;
            if ($a->aktif === $mau) {
                continue;
            }
            $out[] = ['dw_id' => (string) $a->dw_id, 'dari' => $a->aktif ? 'AKTIF' : 'NONAKTIF', 'ke' => $mau ? 'AKTIF' : 'NONAKTIF'];
            if ($terapkan) {
                $this->setAktif($a, $mau);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ crew side

    /**
     * "Jadwal shift saya": approved assignments from 7 days ago to 30 days
     * ahead. Own DW only, DISETUJUI only; read through DwService.
     *
     * @return array{dw_id:string,hari_ini:string,dari:string,sampai:string,rows:array<int,array<string,mixed>>,shift:?array,absen_dw:array,dadakan:array}
     */
    public function jadwalSaya(string $principalId): array
    {
        $dwId = HrisDwAkun::dwIdDari($principalId);
        if ($dwId === null) {
            throw new HrisError('bukan_dw', 'Akun ini bukan akun pekerja harian.', 403);
        }
        $hari = PunchRules::tglWib(PunchRules::ms());
        $dari = gmdate('Y-m-d', strtotime($hari.' UTC') - 7 * 86400);
        $sampai = gmdate('Y-m-d', strtotime($hari.' UTC') + 30 * 86400);
        $daftar = $this->kehadiran->perkaya($this->dw->listAssignments(
            ['dwId' => $dwId, 'status' => ['DISETUJUI'], 'dari' => $dari, 'sampai' => $sampai]));
        $rows = array_map(fn (array $a) => HrisDwKehadiranService::baris($a), $daftar);
        $now = PunchRules::ms();
        $shift = $this->kehadiran->jadwal($dwId, $hari, PunchRules::menitWib($now));

        return ['dw_id' => $dwId, 'hari_ini' => $hari, 'dari' => $dari, 'sampai' => $sampai, 'rows' => $rows,
            'shift' => is_array($shift) ? $shift : null,
            'absen_dw' => $this->kehadiran->status($now, is_array($shift) ? $shift : null),
            'dadakan' => $this->kehadiran->dadakanSaya($dwId, $now)];
    }
}
