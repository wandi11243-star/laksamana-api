<?php

namespace App\Modules\Account\Http\V1;

use App\Auth\AccountRepository;
use App\Auth\Middleware\BatasiAgenRekrutmen;
use App\Auth\OfficeAccess;
use App\Auth\UserSessions;
use App\Modules\Account\Services\AccountService;
use App\Modules\Account\Services\AlarmPinLemah;
use App\Modules\Account\Services\BatasLogin;
use App\Modules\Account\Services\KunciPinLemah;
use App\Modules\Account\Services\PinWajibGanti;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Support\Api\ApiResponse;
use App\Support\Tim;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * /api/v1/auth — Sanctum tokens issued against the existing Office accounts.
 *
 * Credentials are the same ones every Office module uses: username OR full
 * name + PIN, active accounts only (OfficeAccess::userByCredentials); when no
 * staff User matches, a Pekerja Harian login (phone + PIN, #427) is tried.
 * Failed PINs lock the account (BatasLogin). HR, Finance and the owner get a
 * 12-hour token; everyone else keeps the 30-day one so crew phones stay signed in.
 */
class AuthController
{
    public function __construct(
        private readonly OfficeAccess $access,
        private readonly AccountService $account,
        private readonly AccountRepository $users,
        private readonly UserSessions $logins,
        private readonly PinWajibGanti $pinWajib,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:120'],
            'pin' => ['required', 'string', 'max:16'],
            'device' => ['nullable', 'string', 'max:120'],
        ]);

        $login = $data['login'];
        if (BatasLogin::terkunci($login)) {
            return ApiResponse::error('too_many_attempts', 'Too many failed logins. Try again later.', 429,
                ['retryAfter' => BatasLogin::sisaDetik($login)]);
        }

        $row = $this->access->userByCredentials($data['login'], $data['pin']);
        if (! $row) {
            // #427: no staff User matches, so try a Pekerja Harian login (phone + PIN). Same limiter,
            // same answer for every failure, so nobody can tell a DW phone from an unknown name.
            $dw = app(HrisDwAkunService::class)->masuk($data['login'], $data['pin']);
            if ($dw) {
                BatasLogin::berhasil($login);

                return $this->tokenDw($dw, $data['device'] ?? 'api');
            }
            BatasLogin::gagal($login);
            if (app(KunciPinLemah::class)->terkunci($data['login'], $data['pin'])) {
                return ApiResponse::error('akun_dikunci',
                    'Akun dikunci karena PIN tidak diganti dalam 7 hari. Hubungi HRD untuk PIN baru.', 403);
            }

            return ApiResponse::error('invalid_credentials', 'Wrong name/username or PIN, or the account is inactive.', 401);
        }
        BatasLogin::berhasil($login);
        app(AlarmPinLemah::class)->login($row, 'Office (v1)', $request->ip());

        $user = $this->users->tokenOwner($row['id']);
        $berlaku = app(HrisLingkup::class)->pemegangDataPribadi($row)
            ? now()->addHours((int) config('sanctum.token_hours_pengelola', 12))
            : now()->addDays((int) config('sanctum.token_days', 30));
        $bisa = app(HrisLingkup::class)->isAgenRekrutmen($row) ? [BatasiAgenRekrutmen::ABILITY] : ['*'];
        $token = $user->createToken($data['device'] ?? 'api', $bisa, $berlaku);

        return ApiResponse::ok([
            'token' => $token->plainTextToken,
            'tokenType' => 'Bearer',
            'expiresAt' => $token->accessToken->expires_at?->toIso8601String(),
            'user' => $this->access->profile($row) + [
                'tim' => Tim::of($row['keterangan'] ?? ''),
                'email' => mb_strtolower(trim((string) ($row['email'] ?? '')), 'UTF-8'),
                'noHp' => (string) ($row['no_hp'] ?? ''),
                'ulid' => $this->users->userUlid($row['id']),
                // the PIN was set by someone else: choose an own PIN before anything else
                'harusGantiPin' => $this->pinWajib->harus((string) $row['id'], (string) ($row['pin'] ?? '')),
            ],
        ]);
    }

    private function tokenDw(HrisDwAkun $dw, string $device): JsonResponse
    {
        $token = $dw->createToken($device, ['*'], now()->addDays((int) config('sanctum.token_days', 30)));
        $row = $this->access->userById($dw->getKey()) ?? [];

        return ApiResponse::ok([
            'token' => $token->plainTextToken,
            'tokenType' => 'Bearer',
            'expiresAt' => $token->accessToken->expires_at?->toIso8601String(),
            'user' => $this->access->profile($row) + [
                'tim' => [], 'email' => '', 'noHp' => (string) ($row['no_hp'] ?? ''),
                'ulid' => null, 'jenis' => 'DW', 'dw_id' => HrisDwAkun::dwIdDari($dw->getKey()),
                // PIN handed over by HR (new login or reset): choose an own PIN first.
                'harusGantiPin' => $this->pinWajib->harus($dw->getKey()),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $row = $this->access->userById((string) $request->user()->getKey());

        // `tim` is v1 only: profile() is also the legacy whoami shape, which stays as it was.
        return ApiResponse::ok($this->access->profile($row) + AccountService::hrJson($row) + [
            'tim' => Tim::of($row['keterangan'] ?? ''),
            'email' => mb_strtolower(trim((string) ($row['email'] ?? '')), 'UTF-8'),
            'noHp' => (string) ($row['no_hp'] ?? ''),
            'talentaId' => (string) ($row['talenta_id'] ?? ''),
            'ulid' => $this->users->userUlid((string) $row['id']),
            // A DW login keeps only a PIN hash (the row's pin is ''): only the list counts.
            'harusGantiPin' => $request->user() instanceof HrisDwAkun
                ? $this->pinWajib->harus((string) $request->user()->getKey())
                : $this->pinWajib->harus((string) $row['id'], (string) ($row['pin'] ?? '')),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::ok(['loggedOut' => true]);
    }

    public function changePin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currentPin' => ['required', 'string'],
            'newPin' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            // Pekerja Harian only: staff set theirs on PUT /me/username.
            'username' => ['nullable', 'string', 'max:40'],
        ]);
        if ($request->user() instanceof HrisDwAkun) {
            return $this->gantiPinDw($request->user(), $data['currentPin'], $data['newPin'], (string) ($data['username'] ?? ''));
        }
        $id = (string) $request->user()->getKey();
        $row = $this->access->userById($id);
        // Unlike legacy changePin (name only), v1 requires the current PIN.
        if (! $row || trim((string) $row['pin']) !== trim($data['currentPin'])) {
            return ApiResponse::error('invalid_credentials', 'Current PIN is wrong.', 422);
        }
        if (trim($data['newPin']) === trim((string) $row['pin'])) {
            return ApiResponse::error('same_pin', 'The new PIN must differ from the current one.', 422);
        }
        if (PinWajibGanti::pinBawaan($data['newPin'])) {
            return ApiResponse::error('default_pin', 'The default PIN 1111 cannot be chosen.', 422);
        }
        if (PinWajibGanti::lemah($data['newPin'])) {
            return ApiResponse::error('weak_pin', 'This PIN is too easy to guess (repeated digits or a sequence).', 422);
        }
        $this->users->updatePinById($id, $data['newPin']);
        $this->access->forgetUser($id);
        // Every other login of this account ends; this device stays signed in.
        $this->logins->revoke($id, keepTokenId: $request->user()->currentAccessToken()?->id, automation: false);
        $this->pinWajib->hapus($id);

        return ApiResponse::ok(['changed' => true]);
    }

    /** A DW login stores only a PIN hash (hris_dw_akun), so it is checked and set there. */
    private function gantiPinDw(HrisDwAkun $dw, string $lama, string $baru, string $username): JsonResponse
    {
        $baru = trim($baru);
        if (! Hash::check(trim($lama), (string) $dw->pin_hash)) {
            return ApiResponse::error('invalid_credentials', 'Current PIN is wrong.', 422);
        }
        if (Hash::check($baru, (string) $dw->pin_hash)) {
            return ApiResponse::error('same_pin', 'The new PIN must differ from the current one.', 422);
        }
        if (PinWajibGanti::pinBawaan($baru)) {
            return ApiResponse::error('default_pin', 'The default PIN 1111 cannot be chosen.', 422);
        }
        if (PinWajibGanti::lemah($baru)) {
            return ApiResponse::error('weak_pin', 'This PIN is too easy to guess (repeated digits or a sequence).', 422);
        }
        if (trim($username) !== '') {
            try {
                app(HrisDwAkunService::class)->pasangUsername($dw, $username);
            } catch (HrisError $e) {
                return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
            }
        }
        $dw->pin_hash = Hash::make($baru);
        $dw->save();
        // Every other login of this DW ends; this device stays signed in.
        $dw->tokens()->where('id', '!=', $dw->currentAccessToken()?->id ?? 0)->delete();
        $this->pinWajib->hapus($dw->getKey());

        return ApiResponse::ok(['changed' => true]);
    }

    public function setUsername(Request $request): JsonResponse
    {
        $data = $request->validate(['username' => ['present', 'nullable', 'string', 'max:40']]);
        $r = $this->account->applyUsername((string) $request->user()->getKey(), trim((string) ($data['username'] ?? '')));

        return empty($r['ok'])
            ? ApiResponse::error($r['error'], 'Username not accepted.', 422)
            : ApiResponse::ok(['username' => $r['username']]);
    }

    public function updateContact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['nullable', 'string', 'email', 'max:190', 'lowercase'],
            'noHp' => ['nullable', 'string', 'max:32'],
        ]);
        $r = $this->account->applyContact((string) $request->user()->getKey(),
            $data['email'] ?? null, $data['noHp'] ?? null);
        if (empty($r['ok'])) {
            $code = (string) ($r['error'] ?? 'error');
            if ($code === 'email_taken') {
                return ApiResponse::error($code, 'Email not accepted.', 422, ['takenBy' => $r['takenBy'] ?? '']);
            }

            return ApiResponse::error($code, 'Contact not accepted.', 422);
        }

        return ApiResponse::ok(['email' => $r['email'], 'noHp' => $r['noHp']]);
    }
}
