STATUS: COMPLETE
STEPS:
- Step 1 (guard in cancelLocked): done. Added per-day `$this->periode->pastikanTerbuka()` loop (mirrors `approve()`, `HrisRequestService.php:341-346`) inside the `DISETUJUI` branch of `cancelLocked()`, before `refund()`/`writeCells()`. Verified: `php -l app/Modules/Hris/Services/HrisRequestService.php` → "No syntax errors detected".
- Step 2 (locked-cancel test): done. Added `refuses HR cancel of an approved request inside a locked period` to `B2RequestTest.php` using `HrisPeriode::updateOrCreate(['bulan' => '2026-11'], ['status' => 'TERKUNCI'])` (same helper pattern as `JadwalResmiTest.php:103`). Verified: `php artisan test tests/Feature/Hris/B2RequestTest.php` → 14 passed, 87 assertions, exit 0 (the 14 "warnings" are the expected suppressed `file_get_contents(/app/.env)` phpdotenv notices from running with no `.env` per the worktree instructions; zero failures). Existing unlocked-cancel test (`lets HR cancel an approved request with refund and cell cleanup`) still passes. Verified: `php -l` on test file clean; `php vendor/bin/pint --test` on both files → PASS 2 files, exit 0.
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Services/HrisRequestService.php (+4: locked-period guard in cancelLocked)
- tests/Feature/Hris/B2RequestTest.php (+27: HrisPeriode import + 1 new test)
NOTES:
- No STOP condition hit: `HrisPeriodeKunci::pastikanTerbuka()` and the `HrisPeriode` lock-row pattern already existed; no seed surgery needed.
- Commit `8f0fd80` on branch `advisor/002-cancel-locked` (stacked on plan-001 commit `953ebbb`); did not touch plan-001 logic, approve path, or any other file. Did not push. Did not update `plans/README.md` per override.
