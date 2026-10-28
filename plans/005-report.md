STATUS: COMPLETE
STEPS:
- Step 1 (service cap): done. Added `abs($delta) > 365` guard to
  `HrisBalanceService::adjust()` throwing `validation_failed` 422.
  Verification: `php -l` clean on the service file.
- Step 2 (report + audit): done. `approve()` catch now converts only
  `HrisError` / `tidak_berhak:`-prefixed Throwables silently; any other
  Throwable is `report()`ed and converted with a `tak_terduga` details
  flag. `decide()` catches that flag OUTSIDE the rolled-back transaction,
  records `pengajuan_gagal_tulis` audit, and rethrows a clean copy (wire
  shape unchanged). Verification: focused suites green (see Step 3).
- Step 3 (tests): done. `B2BalanceTest`: service-level +/-366 adjust
  throws `validation_failed` 422, saldo untouched, +365 boundary works.
  `B2RequestTest`: hook-injected `RuntimeException` from the cell write
  still returns 422 `jadwal_tulis_ditolak`, status stays `MENUNGGU_HRD`,
  saldo refunded to 12, one `pengajuan_gagal_tulis` audit row exists.
  Verification: `B2BalanceTest` EXIT=0 (10 tests, 58 assertions);
  `B2RequestTest` EXIT=0 (11 tests, 72 assertions);
  `pint --test` PASS on all 4 changed files.
STOPPED BECAUSE: n/a (no STOP condition triggered)
FILES CHANGED:
- app/Modules/Hris/Services/HrisBalanceService.php (cap guard)
- app/Modules/Hris/Services/HrisRequestService.php (report + outer-catch
  audit + `tak_terduga` flag strip + `$ujiGagalTulis` test seam in
  `writeCells`, mirroring `HrisUbahShiftService`)
- tests/Feature/Hris/B2BalanceTest.php (cap test)
- tests/Feature/Hris/B2RequestTest.php (failure-audit test)
NOTES:
- The ubah-shift stub pattern (static `$ujiGagalTulis` hook) transferred
  directly, so no STOP; a container `app()->instance(JadwalService::class,
  $mock)` swap was tried first but the stubbed writer did NOT take effect
  through the HTTP layer (real `tidak_berhak` error observed in a debug
  run), while the same swap worked at service level (audit row written).
  The committed test therefore uses the static hook, exactly like
  `UbahShiftTest`'s roster-write-failure test.
- New prod code beyond the plan's letter: the static test seam (1 property
  + 3 lines), justified by the plan's explicit "mirror ubah-shift" instruction
  and existing precedent (3 such hooks in `HrisUbahShiftService`).
- The `tak_terduga` details flag is stripped before reaching the client
  (verified `DETAILS=[]` in a debug run); no wire-shape change.
- All tests emit a pre-existing phpdotenv warning (`file_get_contents
  (/app/.env)`, no `.env` by design); it affects every test identically,
  does not fail the suite (exit 0), and predates this change.
- First run of the new request test failed (audit count 0) for a real
  reason — the Mockery swap never fired — then passed after switching to
  the hook; not a flake, no re-runs needed otherwise.
- Committed as 0120c89 on `advisor/005-ledger-hardening` (`fix(hris): ...`
  + `Tests:` line). NOT pushed, no PR, no `plans/README.md` touch.
