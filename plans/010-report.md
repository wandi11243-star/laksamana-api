STATUS: COMPLETE
STEPS:
- Step 1 (gate UbahShift seams): done. Gated all three seam reads in
  `terapkan()` on `app()->runningUnitTests()` (no repo precedent for
  `App::` facade; `app()` helper needs no import). Verified: `php artisan
  test tests/Feature/Hris/UbahShiftTest.php` -> 21 warnings (150
  assertions), 0 failures; the three seam tests (crash-after-write,
  race-before-CAS, roster-write-failure) pass with the gate in place,
  proving `runningUnitTests()` is true under the Pest harness
  (phpunit.xml sets APP_ENV=testing; Application::runningUnitTests()
  returns env === 'testing'). No STOP condition triggered.
- Step 2 (grep siblings): done. `grep -rn "ujiGagal\|ujiSesudah\|ujiSebelum\|\$uji"
  app/Modules/Hris/Services/` found one sibling:
  `HrisProfilService::$ujiGagalTulis` (read at tulisAkun). Gated
  identically. Verified: `php artisan test
  tests/Feature/Hris/FProfilKontakTest.php` -> 22 warnings (149
  assertions), 0 failures, including the Account-write-failure seam test.
- Lint/style: done. `php -l` clean on both files; `pint --test` PASS 2 files.
- Baseline check: the `file_get_contents(/app/.e...)` warnings are
  pre-existing env noise (missing .env) — confirmed by stashing the change
  and re-running one test on unmodified code (same 1 warning / 6 assertions).
- Commit: `0e0bb3e fix(hris): gate test-only seams behind runningUnitTests()`
  on `advisor/010-test-seams` (with `Tests:` line). Not pushed. Did NOT touch
  plans/README.md per reviewer override.
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Services/HrisUbahShiftService.php (3 seam reads gated)
- app/Modules/Hris/Services/HrisProfilService.php (1 seam read gated)
NOTES:
- Plan text duplicated `$ujiSesudahTulis` in the seam-name list; verified
  exact names from source: `$ujiGagalTulis`, `$ujiSesudahTulis`,
  `$ujiSebelumCAS` — all three gated, no drift.
- Seams remain publicly settable statics (tests assign them directly); they
  are now simply never *invoked* outside `APP_ENV=testing`. Under a
  long-lived worker (env=production) flipping them is a no-op.
