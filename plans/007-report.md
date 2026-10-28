STATUS: COMPLETE

STEPS:
- Step 1 (inventory) — done. `throw new RuntimeException` producers:
  - `app/Modules/Hris/Services/HrisKaryawanService.php:438`
    `'rosterSaveUserCore: '.($r['error'] ?? '?')` → NOT safe (backend
    function name + error code). Currently swallowed into a `peringatan`
    by `setelahTulis()`, never reaches the boundary, but not allowlisted.
  - `app/Modules/Jadwal/Services/JadwalService.php` (13 throws):
    SAFE (static, no identifiers): `shiftHari butuh dari & sampai
    (YYYY-MM-DD)` (:369), `Sel jadwal tidak valid.` (:597), `Payload
    setting kosong/invalid` (:868), `Pengajuan butuh kru dan tanggal`
    (:1055), `Persetujuan akhir hanya oleh HRD…` (:1123), `Pengajuan ini
    belum disetujui head divisinya…` (:1126), `Hanya pengajuan yang masih
    menunggu head…` (:1131), `Langkah pertama milik head divisi kru
    itu…` (:1134), `Pengajuan ini sudah diputus. Muat ulang dulu.`
    (:1155). NOT SAFE (interpolated identifiers): `Pengguna tidak
    dikenal: '.$uid` (:817, :1068), `Status putusan tidak dikenal:
    '.$status` (:1112), `Pengajuan tidak ditemukan: '.$id` (:1116).
  - No `RuntimeException` throws in `app/Modules/Hris/Http` besides the
    boundary itself; `HrisRequestService` throws only `HrisError`
    (the `:359-362` reword cited in the plan is now an `HrisError`
    `jadwal_tulis_ditolak` wrapper — out of scope per plan, unchanged).
  - Reporting pattern mirrored: `report($e)` before the generic answer,
    same as `HrisKaryawanService::tutupAkun/setelahTulis`. No `lang/`
    dir and no existing generic rejected wording exist, so coined
    `Permintaan tidak dapat diproses. Muat ulang lalu coba lagi.`
    (matches frontend fallback idiom "Muat ulang lalu coba lagi").
  - STOP check: grepped `laksamana-hris/apps/web/src` for every
    producer string. No frontend logic keys on any plain
    RuntimeException text. `Pengaturan.tsx:282` matches /tidak dikenal/
    only under `code === 'validation_failed'` (the `HrisError` settings
    path, untouched). `KotakKeputusan` tests match /sudah diputus/ on
    `HrisError` messages (untouched branch). No STOP triggered.
- Step 2 (allowlist + fallback) — done. `failure()` now `report()`s
  every non-PDO `RuntimeException`, returns the message only on exact
  match against 9-entry `PESAN_AMAN` via `bolehTampil()`, else generic
  `PESAN_GAGAL` with code `rejected` 422. Verification: Unit suite
  green (see below).
- Step 3 (tests) — done. `tests/Unit/HrisFailureTest.php`, 19 tests:
  9 allowlisted messages byte-identical (code+message+422), 7 leak
  cases generic with secret asserted absent (incl. near-miss suffix and
  padded-whitespace cases proving exact match), empty message generic,
  `HrisError` passthrough unchanged, `PDOException`/`Error` → 500
  `server_error`. Verification: Unit green; Pint clean.

Verification command results (docker pattern from preamble):
- `php artisan test --testsuite=Unit` → `Tests: 65 passed (331
  assertions)`, 0 risky, 0 failed.
- `php -l` on both files → no syntax errors.
- `php vendor/bin/pint --test` on both files → PASS (2 files).

FILES CHANGED:
- `app/Modules/Hris/Http/V1/HrisBaseController.php` (PESAN_AMAN
  allowlist, PESAN_GAGAL generic, `bolehTampil()`, `failure()` gating
  + `report()` on the RuntimeException path)
- `tests/Unit/HrisFailureTest.php` (new)

NOTES:
- The controller path in the plan was correct
  (`app/Modules/Hris/Http/V1/HrisBaseController.php`); no drift.
- Judgment call: `Status putusan tidak dikenal: '.$status` classified
  NOT safe (reflects caller input / internal vocabulary) — conservative
  generic fallback, still 422 `rejected`.
- Judgment call: test boots the Laravel app in `beforeAll` (no DB
  touched; `newInstanceWithoutConstructor` skips `OfficeAccess`) so the
  real `JsonResponse` envelope is asserted. First attempt booted inside
  the first test and PHPUnit flagged it risky (suppressed phpdotenv
  warning for the absent `.env`); moving boot to `beforeAll` cleared
  it. `.env` was not created, per instructions.
- Residual (out of scope, unchanged): `HrisRequestService::approve()`
  embeds the raw Jadwal message inside an `HrisError`
  `jadwal_tulis_ditolak` message, which still passes through the
  `HrisError` branch unredacted. Flagging for the reviewer — closing
  that is a producer change the plan explicitly excluded.
