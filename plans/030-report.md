# Report 030: Idempotency keys for CUTI/PH/IZIN requests

STATUS: COMPLETE

## STEPS

### Step 0 — Migration (apply + rollback on test DB only)

- Wrote `database/migrations/2026_10_28_090000_add_idempotency_key_to_hris_pengajuan.php`
  (`Schema::connection('core')`, nullable `idempotency_key` varchar(64) + `UNIQUE(user_id, idempotency_key)`).
- Drift check first: `git diff --stat 029c5a6..HEAD -- <4 plan files>` → empty. No drift.
- `php artisan migrate` on `lakk5493_laksamana_core_test` → `...add_idempotency_key_to_hris_pengajuan ....... DONE` (exit 0).
- `php artisan migrate:rollback --step=1` on same DB → same migration `DONE` (exit 0).
- `php artisan migrate` again → `DONE` (exit 0), leaving the test DB current.
- Verified live: `SHOW COLUMNS ... LIKE 'idempotency_key'` →
  `varchar(64), Null=YES`; `SHOW INDEX` → unique `hris_pengajuan_user_id_idempotency_key_unique` on
  `(user_id, idempotency_key)`.

### Step 1 — Replay semantics (service + controller)

- `HrisRequestService::create()`: validates as before, then a single transaction does
  `lockForUpdate` lookup on `(user_id, idempotency_key)`; same key + same payload
  (MENUNGGU + jenis + dari + sampai + alasan + lampiran presence/nama) → returns old row with
  new public `$dibuat=false`; anything else → 409 `idempotency_bentrok` with the sibling-verbatim
  message `Kunci ini sudah dipakai pengajuan lain. Pakai kunci baru.` Attachment is stored only on
  the create branch, so replays never orphan a file. Audit record kept for both paths (mirrors siblings).
- `HrisRequestController::store()`: accepts optional `idempotency_key` (max 64), answers
  201 on create / 200 on replay (same pattern as storeUbah/storeKoreksi/storeMine).
- Verify: `php -l` clean on both PHP files; `vendor/bin/pint --test` PASS on all touched PHP files.

### Step 2 — Team B review gate

- FLAGGED, not treated as STOP. Recorded here and in the commit message body:
  "Team B review requested via executor report — pending maintainer action
  (migrasi menyentuh core, jangan merge sebelum disetujui)."
- Implemented and tested fully; no merge/push performed (branch `advisor/030-requests-idempotency`,
  commit `3565ce6`).

### Step 3 — Tests + docs

- 3 new tests in `tests/Feature/Hris/B2RequestTest.php`:
  1. same key+payload double-submit → 201 then 200, same id, exactly 1 row, balance untouched;
  2. same key + different `alasan` → 409 `idempotency_bentrok`;
  3. no key → two identical submits create two rows, both 201 (old-client compat).
- `docs/api/hris.md` POST `/hris/requests` row: documents optional `idempotency_key`, 201/200/409.
- `docs/api/openapi.json` `postApiV1HrisRequests`: summary notes replay, request schema gains optional
  `idempotency_key`, responses gain 200 (replay) + 409 (key reuse). File validated as JSON.
- Verify — `php artisan test tests/Feature/Hris/B2RequestTest.php` → **13 passed (78 assertions),
  0 failed** (13 warnings, all the pre-existing environmental `file_get_contents` warning —
  also present on the untouched `KoreksiAbsenTest`, verified via `--filter=replays`: 1 warning, 7 assertions).
- Adjacent callers of `create()` re-verified serially, all green (warnings only, 0 failed):
  `HrisPulangAktorTest` 3 passed (19 assertions), `HrisProjectionTest` 6 passed (23 assertions),
  `B4PerhatianTest` 12 passed (47 assertions).
- `Tests:` line is in the commit message (counts above).

## STOPPED BECAUSE

Not stopped. One STOP-condition item is explicitly unproven (per plan: note and move on):
concurrent same-key POST two-connection proof was NOT attempted — other executors were running
suites against the same shared test DB (`127.0.0.1:3307`) at the same time, so any concurrency
observation would be unreliable. The unique index plus `lockForUpdate` re-read IS the mechanism
(identical to the three sibling endpoints); no extra handling added.

## FILES CHANGED

- `database/migrations/2026_10_28_090000_add_idempotency_key_to_hris_pengajuan.php` (new)
- `app/Modules/Hris/Services/HrisRequestService.php` (replay in `create()` + `$dibuat` flag)
- `app/Modules/Hris/Http/V1/HrisRequestController.php` (`store()` optional key, 201/200)
- `tests/Feature/Hris/B2RequestTest.php` (3 new idempotency tests)
- `docs/api/hris.md` (request-row contract)
- `docs/api/openapi.json` (`postApiV1HrisRequests` 200/409 + `idempotency_key` schema)

Committed as `3565ce6` on `advisor/030-requests-idempotency`. NOT pushed, no PR opened.
`plans/README.md` untouched per override.

## NOTES

- Only still-`MENUNGGU` rows replay; a key whose row already moved on answers 409 — this mirrors
  the sibling `ajukan()` replay guards exactly (`HrisUbahShiftService:102-107`,
  `HrisKoreksiAbsenService:111-116`, `HrisProfilService:179-183`).
- Replay compares jenis + dates + alasan + lampiran presence/nama (stricter than koreksi, which
  ignores jam/alasan — deliberate: a changed request must 409 rather than silently replay).
- Two transient `migrate:fresh` failures seen mid-session (missing `migrations` table /
  `cache_locks already exists`) were caused by concurrent `migrate:fresh` runs from other agents
  (wt-006, wt-014) on the shared test DB, not by this change; a solo `migrate:fresh` completed
  cleanly including the new migration, and all suites passed on quiet windows.
- IZIN-without-proof still 422s before any key lookup; CUTI/PH balance check still pre-filing;
  no-key behavior byte-identical to before (transaction-wrapped single insert).
