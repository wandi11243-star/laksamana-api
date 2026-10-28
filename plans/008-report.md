STATUS: COMPLETE
STEPS:
- Step 1 (consumer check) — done. Greps across wt-008 (`hangus_dekat|segera hangus|tambahBulan`, `hangus_dekat|ringkas\(|balances/me`), sibling `laksamana-office-vue` (`hangus_dekat`: no match, exit 1), and legacy `laksamana-office` (`hangus_dekat`: no match, exit 1). Only producer is `HrisBalanceService::ringkas`; only docs mentions are the `balances/me` table row and the openapi path summary (display-level, no semantic dependence). `tambahBulan` other call sites (3-month PH expiry, 12-month rekrutmen retention) compute real expiry dates, not the display window. No consumer needs the 1-month window → proceeded, no STOP.
- Step 2 (align + document) — done. `ringkas()` now uses `date('Y-m-d', strtotime($today.' +14 days'))`, same expression as `HrisPerhatianService::phSegeraHangus`; `docs/api/hris.md` `balances/me` row documents the 14-day window and its parity with `ph_hangus`.
  - `php -l` on both edited PHP files: "No syntax errors detected" x2.
  - `pint --test` on both files: PASS, 2 files.
  - Focused suite `php artisan test tests/Feature/Hris/B2BalanceTest.php` (serial, docker env pattern): 9 tests, 52 assertions, 0 failures — including new threshold test (old expectation: 1-month window/placeholder comment; new: +10/+14-day batches flagged, +20-day batch not flagged; fresh 3-month batch asserts `hangus_dekat` empty). All 9 tests carry a pre-existing `file_get_contents(/app/.env)` warning, verified present on the clean tree via `git stash` + rerun (missing-.env-by-design artifact, unrelated to this change).
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Services/HrisBalanceService.php (ambang 1 month → +14 days)
- tests/Feature/Hris/B2BalanceTest.php (updated stale comment + empty-window assertion; new 14-day threshold test)
- docs/api/hris.md (window documented on balances/me row)
NOTES:
- Boundary is inclusive (`kedaluwarsa <= ambang`), matching perhatian's `whereBetween([$today, $batas])` at the +14-day edge; both verified by the new test's exact-+14-day batch.
- Pre-existing minor asymmetry left untouched (out of scope): `ringkas()` flags already-expired-but-unprocessed batches (`<= ambang` with no lower bound) while perhatian's `whereBetween` starts at today.
- Committed as 478eb64 on advisor/008-hangus-14d, not pushed. plans/README.md index update skipped per override.
