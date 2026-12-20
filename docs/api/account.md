# Account API v1 — contract

This is the contract for **laksamana-office-vue**, the old laksamana-office if it migrates, and any other app.

- **Base URL:** `/api/v1/account` (plus `/api/v1/auth` and `/api/v1/me`).
- **Auth:** `Authorization: Bearer <token>`, obtained from `POST /api/v1/auth/login {login, pin}` (`login` = username or full name). Every account may open the rosters; administration needs the module the row says (`*` = Superadmin for Kelola User / Kelola Akses, `jadwal` admin for Pengelola Roster).
- **Envelope:**
  - success: `{data, meta?}`
  - failure: `{error: {code, message, details?}}`
- **PINs:** v1 never returns a PIN, except `GET /account/users/{id}/pin` (Superadmin only, one account per request, every request logged as `account.pin_dilihat`). Lists never carry PINs.
- **Same rules as the legacy `account-api-mysql` actions:** every refusal below is the legacy error code, so the old screens and the new contract cannot drift.

## Screen → endpoint map

The Office screens (`deploy/index.html`: Kelola User / Kelola Akses; `deploy/jadwal/index.html`: Data Pegawai):

| Screen | Endpoints |
|---|---|
| Login / logout | `auth/login`, `auth/logout` |
| Current user | `GET /me`, `GET /me/badges`, `PUT /me/pin`, `PUT /me/username`, `PUT /me/contact` |
| Kelola User (list, add, edit, import Excel) | `GET /users`, `POST /users`, `PATCH /users/{id}`, `POST /users/bulk` |
| Kelola User (activate/deactivate, delete) | `PUT /users/{id}/active`, `DELETE /users/{id}` |
| Kelola Akses (checkboxes, per Modul) | `GET /users` (`modules`, `grants`, `denies`, `adminModules` per user + `meta.rules`), `PUT /users/{id}/access`, `PUT /users/{id}/admin`, `listAccess` |
| Kelola Akses (Modul registry) | `GET /modules`, `POST /modules`, `PATCH /modules/{key}` |
| Sheet migration / Talenta import | `POST /import` |
| Read-only rosters (any account) | `GET /account/roster`, `GET /account/modules/{module}/members` |
| Data Pegawai (Jadwal, Pengelola Roster) | `POST /account/roster`, `PATCH /account/roster/{id}`, `PUT /account/roster/{id}/active`, `DELETE /account/roster/{id}` |

`GET /users` already carries everything the legacy `listAccess` returned per user (`modules`, `adminModules`, plus the raw `grants`/`denies`), so there is no separate listAccess endpoint.

## Auth

| Method | Path | Notes |
|---|---|---|
| POST | `/api/v1/auth/login` | `{login, pin, device?}`. Username first, then full name; active accounts only. 5 wrong PINs lock the account for 15 minutes from every IP (429 `too_many_attempts`, `retryAfter` seconds; the legacy login shares the counter). Returns `{token, tokenType, expiresAt, user}`: the token lasts 12 hours (`SANCTUM_TOKEN_HOURS_PENGELOLA`) for HR, Finance and the owner, 30 days (`SANCTUM_TOKEN_DAYS`) for everyone else; `user.harusGantiPin` = true when the PIN was set by someone else (new account, admin reset): the client must send the user to `PUT /me/pin` first (also on `GET /me`). It is also true for every account whose PIN is still the default `1111`, listed or not (owner, Des 2026). Accounts are marked on create (`POST account/users`, `POST account/roster`, a new `POST account/investor-akun`) and when an admin changes the PIN (`PATCH account/users/{id}` with a different `pin`); the list lives in `storage/app/private/account/pin-wajib-ganti.json`, not in the legacy table. Wrong/inactive → 401 `invalid_credentials`. |
| POST | `/api/v1/auth/logout` | Revokes the current token. → `{loggedOut: true}` |
| GET | `/api/v1/me` | The caller's profile (`id, name, username, keterangan, modules, adminModules, headDivisi`, the six HR columns, `tim`, `email`, `noHp`, `talentaId`, `ulid`). `email` is `''` when empty. `tim` = `[{key, label}]`, the Beranda teams read whole-word from the Tim column (`AppSupportTim`; several per User, never an access rule). v1 only: legacy `whoami` is unchanged. |
| PUT | `/api/v1/me/pin` | `{currentPin, newPin}`. Unlike legacy `changePin` this verifies the current PIN. Wrong → 422 `invalid_credentials`; the same PIN again → 422 `same_pin`; `1111` → 422 `default_pin`; any other weak PIN (one digit repeated, a straight run such as `1234`/`9876`, a common pattern such as `2468`) → 422 `weak_pin` (legacy `changePin` answers `bad_pin` for both); bad shape → 422 `validation_failed`. Success clears `harusGantiPin`. |
| PUT | `/api/v1/me/username` | `{username}` (may be `null`/empty to clear). → `{username}`. Invalid → 422 `bad_username`; taken → 422 `username_taken`. |
| PUT | `/api/v1/me/contact` | `{email?, noHp?}` (either may be `null`/empty to clear). `email` must be a lowercase email ≤190 chars and unique when filled; `noHp` is trimmed ≤32 chars. → `{email, noHp}`. Bad shape → 422 `validation_failed`; bad email → 422 `bad_email`; taken → 422 `email_taken`; bad phone → 422 `bad_no_hp`. |
| GET | `/api/v1/me/badges` | `{modul: {layar: n}}` — the red menu counts of the Beranda "Perlu tindakan" list in one call (api#311), so the home screen no longer opens 8–15 full states for numbers. Each rule twins the client's own `lencana()` (`modul-shell.ts`): `absensi.antrean` (queue length, HR only), `reservasi.dashboard` + `reservasi.lonceng` (today's Pending), `marketing.lonceng` (unread notifications), `konten.approval` (content waiting), `event.approval` + `event.lonceng` (plans awaiting decision + pending refunds), `jadwal.pengajuan` (requests this person can decide now), `dw.antrean` + `dw.permintaan` (desk queue + own-division requests). Only modules the caller may open appear; counts include zeros (the client shows `n > 0`). Read-only. |

Weak PINs (LM-SEC-006, Des 2026), from the day in `PIN_LEMAH_MULAI` (unset = off): a staff token (`*` ability) whose account must change its PIN (`harusGantiPin`) gets 403 `pin_wajib_ganti` on every v1 route except `GET /me`, `PUT /me/pin` and `POST /auth/logout`; machine tokens are never stopped. The nightly `account:kunci-pin-lemah` (01:30 WIB) locks an active account still on a weak PIN 7 days after `PIN_LEMAH_MULAI` or after it was marked, whichever is later: its PIN becomes a random string nobody can type and its logins end (machine tokens stay); superadmins are only reported. A login that types the OLD PIN of an account locked that way (and not yet given a new PIN by HR) answers 403 `akun_dikunci` (legacy `login`: error `akun_dikunci`); any other wrong PIN stays 401 `invalid_credentials`, so a name alone never reveals a lock (only a hash of the old PIN is kept). A login with a weak PIN, and the nightly summary, go to the owner's WhatsApp (`PIN_LEMAH_WA`). The legacy login and the `callerName`+`callerPin` gates share the v1 login limiter (10 failures / 15 min per IP+name; legacy login then answers `too_many_attempts`).

Logins end with the credential: `PUT /me/pin` signs out every other login of the account (this token stays); a PIN reset by someone else signs out all of them; switching an account off (and back on) or deleting it also drops its machine tokens. Clients see 401 `unauthenticated` (legacy: `invalid_token`) and must log in again. Details: `docs/modules/account.md`.

## Users (Superadmin)

| Method | Path | Notes |
|---|---|---|
| GET | `/users` | Every real user: identity + HR columns + `modules`, `grants`, `denies`, `adminModules`, `ulid`. `meta.modules` = active Modul keys; `meta.rules` = `{bawaan, terbatas, adminBawaan}` for drawing the checkboxes. Never a PIN. |
| POST | `/users` | Body as `saveUser` (`name` required; `pin` empty → `1111`; `active`; `keterangan`; `noHp`; `email` lowercase ≤190, unique when filled, empty clears; `talentaId`; `username`; the six HR columns). → `201 {id, email, noHp}`. Duplicate name/username → 422 `name_taken`/`username_taken`; duplicate email → 422 `email_taken`; duplicate Talenta ID → 422 `talenta_taken`; bad email → 422 `bad_email`. |
| PATCH | `/users/{id}` | Same body. An empty/omitted `pin` keeps the old PIN (v1 never falls back to `1111` on edit). An omitted `email` keeps the old email ( unlike `noHp`, which clears when omitted — legacy `saveUser` behaviour). → `{id, email, noHp}` |
| GET | `/users/{id}/pin` | The PIN of one account → `{id, pin}`. Superadmin only (like the whole group). Logged (`account.pin_dilihat`, who looked and at which account). Unknown id or a Pekerja Harian principal → 404. |
| POST | `/users/bulk` | `{users: [{…saveUser…, _baris?}]}`, 1–500 rows (legacy `saveUsers`). Each row goes through the same `saveUser` rules. → `201 {sukses, gagal, baris:[{baris, nama, error, takenBy}]}`. Empty → 422 `empty`; over 500 → 422 `too_many`. |
| PUT | `/users/{id}/active` | `{active: bool}`. → `{id, active}`. Self → 422 `cannot_deactivate_self`; another Superadmin → 422 `cannot_deactivate_admin`. |
| DELETE | `/users/{id}` | Permanent delete of a **deactivated** account (+ its grants/admins). Active → 422 `must_deactivate_first`; self → 422 `cannot_delete_self`; Kepala Divisi on core → 409 `is_kepala_divisi`. → `{}` |
| PUT | `/users/{id}/access` | `{module, access: bool}`. Upserts one Izin Akses / Larangan. → `{}` |
| PUT | `/users/{id}/admin` | `{module, admin: bool}`. `module: '*'` promotes/demotes a Superadmin. The caller cannot drop its own `*` when it is the last Superadmin → 422 `last_superadmin`. → `{userId, module, admin}` |

## Modul registry (Superadmin)

| Method | Path | Notes |
|---|---|---|
| GET | `/modules` | Rows `{key, label, active}` in display order. `?all=1` includes inactive Moduls. |
| POST | `/modules` | `{modules: [{key, label?}]}` (legacy `syncModules`). **Adds new keys only**; an existing key is never touched and never deleted. → `201 {added: [key]}` |
| PATCH | `/modules/{key}` | `{label?, active?}` (legacy `saveModule`). `key` is never changed. Unknown key → 404 `not_found`; no key → 422 `missing_key`. → `{}` |

## One-time import (Superadmin)

| Method | Path | Notes |
|---|---|---|
| POST | `/import` | Legacy `import`: `{users?, modules?, grants?, admins?}` upserted in that order (users first, so grants/admins resolve). Users are keyed by `id`, modules by `key`; a blank Talenta ID in an incoming user does not erase the stored one. → `{diproses: {users, modules, grants, admins}}` |

## Investor account (Finance → Brankas)

| Method | Path | Auth | Notes |
|---|---|---|---|
| POST | `/account/investor-akun` | admin of `investor`, `brankas` or `finance` (or Superadmin) | Legacy `investorAkun` (6 Oct 2026). `{userId}` **links** an existing account: that account is not changed in any column. `{name, noHp?, pin}` **creates** one (`keterangan: "Investor"`, active; `pin` required, 4–6 digits → 422 `bad_pin`; empty name → 422 `missing_fields`; taken name → 422 `name_taken`). Both grant module `investor` (never admin, never revokes anything). Unknown `userId` → 404. → `{id, name}` (no PIN). Brankas stores `id`/`name` as the investor record’s `akunId`/`akunNama`; the picker of existing accounts reads `GET /account/roster`. |

## Rosters

| Method | Path | Auth | Notes |
|---|---|---|---|
| GET | `/account/roster` | any account | All users with Tim + HR columns (never PINs). Same as legacy `listDivisiRoster`. |
| GET | `/account/modules/{module}/members` | any account | Users holding that Modul, with `isModuleAdmin`. Same as legacy `listModuleRoster`. |
| POST | `/account/roster` | `jadwal` admin | Pengelola Roster (`rosterSaveUser`): add a crew member. Only identity columns are accepted (`name`, `keterangan`, `noHp`, `email`, `talentaId`, `active`, the six HR columns) — never `grants`/`admins`/`username`. → `201 {id}` |
| PATCH | `/account/roster/{id}` | `jadwal` admin | Same identity whitelist; keeps the old PIN. `email`/`noHp` are returned as `{id, email, noHp}`. When `active` is sent it is applied through the `rosterSetActive` rules below, so a PATCH cannot deactivate the caller or a Superadmin (422 `cannot_deactivate_self` / `cannot_deactivate_admin`). → `{id}` |
| PUT | `/account/roster/{id}/active` | `jadwal` admin | Legacy `rosterSetActive`. Anything but an explicit `false` means active. → `{id, active}`. Self → 422 `cannot_deactivate_self`; Superadmin → 422 `cannot_deactivate_admin`. |
| DELETE | `/account/roster/{id}` | `jadwal` admin | Legacy `rosterHapusUser`. Only a **deactivated** non-Superadmin, non-self row. → `{id, nama}`. Refusals: 422 `must_deactivate_first`, `cannot_delete_self`, `cannot_delete_admin`; on core 409 `is_kepala_divisi`. |

## Conditional GET (all `/api/v1` reads, api#397)

A `200` JSON answer to a GET that has no ETag of its own carries a weak `ETag` (hash of the body),
`Cache-Control: private, no-cache` and `Vary: Authorization`. Sending that value back as
`If-None-Match` returns an empty `304`. Browsers do this by themselves, so `fetch()` callers need
no change. Answers that already carry a version `ETag` (the `If-Match` value for writes) are left
as they are.

## Errors

| Status | code |
|---|---|
| 401 | `unauthenticated`, `invalid_credentials`, `too_many_attempts` |
| 403 | `forbidden` (module not granted / not a Superadmin / not a Pengelola Roster), `pin_wajib_ganti` (change the PIN first), `akun_dikunci` (login: account locked for a weak PIN, ask HR for a new PIN) |
| 404 | `not_found` |
| 409 | `is_kepala_divisi` |
| 422 | `validation_failed`, `missing_fields`, `missing_key`, `empty`, `too_many`, `name_taken`, `username_taken`, `email_taken`, `talenta_taken`, `bad_username`, `bad_email`, `bad_no_hp`, `last_superadmin`, `cannot_delete_self`, `cannot_delete_admin`, `must_deactivate_first`, `cannot_deactivate_self`, `cannot_deactivate_admin`, `bad_pin`, `default_pin`, `weak_pin`, `same_pin` |
