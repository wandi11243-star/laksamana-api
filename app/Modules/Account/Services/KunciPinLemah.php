<?php

namespace App\Modules\Account\Services;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Auth\UserSessions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * `account:kunci-pin-lemah` (LM-SEC-006, Des 2026), nightly. An ACTIVE account
 * still on a weak PIN (PinWajibGanti::lemah) TENGGAT_HARI days after it was
 * asked to change — the later of services.pin_lemah.mulai and its mark in the
 * wajib-ganti list — is locked: its PIN becomes a random non-numeric string
 * nobody can type on the PIN pad, and its logins end (machine tokens stay, so
 * n8n keeps working). The account and its data stay; HR gives it a new PIN in
 * Kelola Akun, which marks it again (7 more days to choose its own).
 *
 * Superadmins are never locked (locking every superadmin would leave nobody to
 * unlock); they are named in the owner's summary instead. Without
 * services.pin_lemah.mulai nothing is locked. Locks are recorded in
 * storage/app/private/account/pin-terkunci.json.
 */
class KunciPinLemah
{
    private const BERKAS = 'account/pin-terkunci.json';

    public function __construct(
        private readonly AccountRepository $users,
        private readonly OfficeAccess $access,
        private readonly UserSessions $logins,
        private readonly PinWajibGanti $pinWajib,
    ) {}

    public static function mulai(): ?CarbonImmutable
    {
        $m = trim((string) config('services.pin_lemah.mulai'));

        return $m === '' ? null : CarbonImmutable::parse($m, 'Asia/Jakarta')->startOfDay();
    }

    /** When this account's grace ends, or null when nothing is enforced yet. */
    public function batas(string $id): ?CarbonImmutable
    {
        $mulai = self::mulai();
        if (! $mulai) {
            return null;
        }
        $sejak = $this->pinWajib->sejak($id);
        $dari = $sejak ? CarbonImmutable::parse($sejak)->max($mulai) : $mulai;

        return $dari->addDays(PinWajibGanti::TENGGAT_HARI);
    }

    /**
     * @return array{dikunci: list<array{id:string,nama:string}>, superadmin: list<array{id:string,nama:string}>, menunggu: int}
     */
    public function jalankan(bool $coba = false): array
    {
        $hasil = ['dikunci' => [], 'superadmin' => [], 'menunggu' => 0];
        if (! self::mulai()) {
            return $hasil;
        }
        foreach ($this->users->allUsers() as $u) {
            $id = trim((string) ($u['id'] ?? ''));
            if ($id === '' || (int) ($u['active'] ?? 0) !== 1 || ! PinWajibGanti::lemah((string) ($u['pin'] ?? ''))) {
                continue;
            }
            $akun = ['id' => $id, 'nama' => trim((string) ($u['name'] ?? $id))];
            if (now()->lt($this->batas($id))) {
                $hasil['menunggu']++;

                continue;
            }
            if ($this->access->isSuperadmin($id)) {
                $hasil['superadmin'][] = $akun;

                continue;
            }
            if (! $coba) {
                $this->kunci($id, (string) $u['pin']);
            }
            $hasil['dikunci'][] = $akun;
        }

        return $hasil;
    }

    private function kunci(string $id, string $pinLama): void
    {
        $this->users->updatePinById($id, 'kunci-'.Str::random(24));
        $this->access->forgetUser($id);
        $this->logins->revoke($id, automation: false);
        // a later reset by HR marks it again with a fresh date
        $this->pinWajib->hapus($id);
        // only a hash of the old PIN: enough to tell its owner "dikunci" at login, never readable
        Cache::lock('pin-terkunci', 10)->block(5, function () use ($id, $pinLama) {
            $d = self::daftar();
            $d[$id] = ['at' => now()->toIso8601String(), 'pin' => password_hash(trim($pinLama), PASSWORD_DEFAULT)];
            Storage::disk('local')->put(self::BERKAS, (string) json_encode($d));
        });
    }

    /** @return array<string, array{at:string, pin:string}> */
    private static function daftar(): array
    {
        $disk = Storage::disk('local');
        $d = $disk->exists(self::BERKAS) ? json_decode((string) $disk->get(self::BERKAS), true) : null;

        return is_array($d) ? array_filter($d, 'is_array') : [];
    }

    /**
     * A failed login that typed the OLD PIN of an account this job locked, which is
     * still locked (HR has not given it a new PIN): the client may say "dikunci,
     * hubungi HRD" instead of "PIN salah". Any other wrong PIN stays a plain wrong
     * PIN, so a name alone never tells whether an account is locked.
     */
    public function terkunci(string $login, string $pin): bool
    {
        $d = self::daftar();
        if ($d === [] || trim($login) === '' || trim($pin) === '') {
            return false;
        }
        $row = $this->users->identityClash(trim($login), '');
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '' || ! isset($d[$id])) {
            return false;
        }
        $u = $this->access->userById($id);

        return $u && (int) ($u['active'] ?? 0) === 1 && str_starts_with((string) ($u['pin'] ?? ''), 'kunci-')
            && password_verify(trim($pin), (string) $d[$id]['pin']);
    }

    /** @param array{dikunci: list<array{id:string,nama:string}>, superadmin: list<array{id:string,nama:string}>, menunggu: int} $h */
    public static function ringkasan(array $h): string
    {
        $nama = fn (array $l) => implode("\n", array_map(fn ($a) => "• {$a['nama']} ({$a['id']})", $l));
        $t = '🔒 Kunci PIN lemah — '.now('Asia/Jakarta')->format('d M Y')."\n";
        if ($h['dikunci']) {
            $t .= "\nDikunci (".count($h['dikunci'])."), minta HR beri PIN baru bila masih dipakai:\n".$nama($h['dikunci'])."\n";
        }
        if ($h['superadmin']) {
            $t .= "\nSuperadmin masih PIN lemah (tidak dikunci otomatis, ganti segera):\n".$nama($h['superadmin'])."\n";
        }

        return $t."\nMasih dalam tenggat: {$h['menunggu']} akun.";
    }
}
