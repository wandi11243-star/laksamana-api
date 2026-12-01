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
- **`listDivisiRoster`, `listModuleRoster` and `sessionRefresh` need the Office session** (owner decision, 2026-12-02, security fix). All three answered anyone and exposed phone numbers, HR columns and access profiles. They now take `sesi` (the legacy session token only): missing, unknown, expired or deactivated → `invalid_token`. `listModuleRoster` then keeps `missing_module`. `sessionRefresh` returns the session owner; a different `userId` → `forbidden` (`missing`, `not_found`, `inactive` are no longer returned). Member fields are unchanged: any signed-in User still sees them (v1 does too). Any client of this URL must send `sesi`. Pinned by `tests/Feature/Account/LegacyRosterAuthTest.php`; their parity cases were removed.
