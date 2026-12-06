# account — DONE

The legacy source is `account-mysql/` in laksamana-office. The old URL was `/account-api-mysql/api.php` and it pointed at database `lakk5493_db_account`.

This module is the Office SSO: users, which modules each user may open (grants), module admins, and session tokens.

## Where each piece lives

| What | Where |
|---|---|
| Module-access truth table | `app/Auth/OfficeAccess.php`, ported from `modul_untuk`, `admin_modul_untuk`, the built-in rules and the restricted-module rules |
| Old 64-hex session tokens | `app/Auth/LegacySessions.php` |
| Business rules (every `aksi_*`) | `app/Modules/Account/Services/AccountService.php` |
| Compatibility controller | `app/Modules/Account/Http/Legacy/AccountLegacyController.php`, exposing all 25 legacy actions |
| New API | `app/Modules/Account/Http/V1/*`: `auth/login`, `auth/logout`, `me`, `me/pin`, `me/username`, `account/roster`, `account/modules/{m}/members`, `account/roster*` (Pengelola Roster: save / patch / active / delete), `account/users*` + `account/users/bulk` + `account/import` (superadmin), `account/modules` (`GET`, `POST` sync, `PATCH {key}`). Full contract: `docs/api/account.md`. |

## Verification

- Parity: `tools/parity/cases/account.json`, 139/139 identical.
- Tests: `tests/Feature/Account/AuthTest.php`, `tests/Feature/Account/AccountAdminV1Test.php` (v1 back-fill, #6).
- Contract: `docs/api/account.md`.

## Known differences

These are deliberate:

- `ping` and `stats` report `backend: 'laravel'` instead of `'php-mysql'`.
- DB errors are masked as `kesalahan database` unless `APP_DEBUG` is on.
- **radar** is a built-in module for EVERY account (legacy `modul_bawaan_untuk`, 27 Sep 2026), kept even when the Tim lookup fails; an explicit per-user access=0 grant still removes it. It is not listed in `aturanBawaan()` — legacy `aturan_bawaan()` does not list it either.
- Tim "FOH" grants the built-in jadwal access: the owner-decided #3 fix, not yet in laksamana-office's legacy PHP.
- **`changePin` needs the Office session** (owner decision, 2026-12-01, security fix). Legacy took `{name, newPin}` with no proof of identity, so anyone could set any account's PIN. It now takes `{sesi, newPin, name?}`: the account is the owner of `sesi` (the legacy session token only, never a Bearer token). Missing, unknown, expired or deactivated → `invalid_token`; a `name` that is not the caller's → `forbidden`; then `bad_pin`. `missing` and `not_found` are no longer returned. Only that one account changes, even when names repeat. Any client of this URL must send `sesi`. The old PHP in laksamana-office is not changed by this repo. Pinned by `tests/Feature/Account/LegacyChangePinTest.php`; the parity case `changePin bad` was removed.
- **`listDivisiRoster`, `listModuleRoster` and `sessionRefresh` need the Office session** (owner decision, 2026-12-02, security fix). All three answered anyone and exposed phone numbers, HR columns and access profiles. They now take `sesi` (the legacy session token only): missing, unknown, expired or deactivated → `invalid_token`. `listModuleRoster` then keeps `missing_module`. `sessionRefresh` returns the session owner; a different `userId` → `forbidden` (`missing`, `not_found`, `inactive` are no longer returned). Any client of this URL must send `sesi`. Pinned by `tests/Feature/Account/LegacyRosterAuthTest.php`; their parity cases were removed.
- **Weak PINs are enforced** (owner decision, 2026-12-06, security fix LM-SEC-006). `PinWajibGanti::lemah()` = empty, `1111`, one digit repeated, a straight run up/down of 4+ digits, or a short list of common patterns. No weak PIN is accepted as a new PIN (v1 `weak_pin`/`default_pin`, legacy `bad_pin`). From `PIN_LEMAH_MULAI` the `WajibGantiPin` middleware limits a staff token that must change its PIN to `/me`, `PUT /me/pin` and logout, and `account:kunci-pin-lemah` locks accounts still on a weak PIN after 7 days (superadmins are only reported; locks listed in `storage/app/private/account/pin-terkunci.json` with a hash of the old PIN). Typing that old PIN at login answers `akun_dikunci` until HR sets a new PIN; other wrong PINs stay `invalid_credentials`/`invalid`. HR unlocks by giving a new PIN in Kelola Akun, which marks the account again. The legacy login and the `callerName`+`callerPin` gates share the v1 login limiter. A weak-PIN login WhatsApps the owner (`PIN_LEMAH_WA`, once per account per day). The old PHP in laksamana-office is not changed. Pinned by `tests/Feature/Account/PinLemahTest.php`.
- **Logins end with the credential** (owner decision, 2026-12-04, security fix LM-SEC-012). Legacy kept old session tokens alive after a PIN change, and they worked again once a deactivated account was switched back on. Now both the old `sesi` tokens and the Sanctum tokens of the account are deleted (`App\Auth\UserSessions`): all of them when the account is switched off, switched back on or deleted, and when an import changes it that way; all but machine tokens (`automation:read` only) when its PIN is changed or reset; the owner changing the PIN keeps the login that asked (`PUT /me/pin`: that token; legacy `changePin`: that `sesi`). Saving an active account without a new PIN signs nobody out. Writes made by the old PHP in laksamana-office do not revoke. Pinned by `tests/Feature/Account/SesiDicabutTest.php`.
- **Roster fields are minimised per viewer** (owner decision, 2026-12-02, LM-SEC-005 stage 2). In the legacy `listDivisiRoster`/`listModuleRoster` and in v1 `GET account/roster`, `GET account/modules/{module}/members` and `GET jadwal/roster` (open to every holder of `jadwal`; HRIS services call `JadwalService::rosterWithDivisi()` directly and keep the full rows), `noHp`, `email`, `talentaId` and the six HR columns (`branch`, `organization`, `jobPosition`, `jobLevel`, `employmentStatus`, `joinDate`) are `''` unless the viewer is a superadmin, an admin of `jadwal` (Tim HRD included) or `hr`, or a member of `hr`. Members of `marketing` also get `noHp` (their PIC dropdown). A viewer's OWN row is always complete. Keys stay in the row; the legacy replies add `hrTerlihat` and `hpTerlihat` so a page can tell "hidden" from "empty" (the v1 list shape is unchanged). Name, `keterangan`, `active`, `username` and module flags are not restricted. `AccountService::divisiRoster()` / `moduleMembers()` called without a viewer id (internal callers such as `Sesi`) stay unrestricted. Effect: a head who is not HRD / admin of `jadwal` no longer gets Employee IDs, so the Jadwal page refuses the Talenta Excel export for them. Pinned by `tests/Feature/Account/RosterMinimisasiTest.php`.
