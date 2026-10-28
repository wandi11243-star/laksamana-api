STATUS: COMPLETE
STEPS:
- Step 1 (add field): done. `php -l app/Modules/Hris/Services/HrisRequestService.php` -> "No syntax errors detected".
- Step 2 (test + docs): done. Focused suite `php artisan test tests/Feature/Hris/B2RequestTest.php` -> 11 passed, 0 failed (73 assertions); `vendor/bin/pint --test` on both PHP files -> PASS 2 files.
STEPS VERIFICATION DETAIL:
- First suite run caught a real assertion bug in the new test (ms window vs second-precision `created_at`); fixed the window to `[sebelum - 1000, sesudah]` and re-ran green.
FILES CHANGED:
- app/Modules/Hris/Services/HrisRequestService.php (+1 line in `shape()`)
- tests/Feature/Hris/B2RequestTest.php (+1 test `exposes diajukan_at as the filing time in ms`)
- docs/api/hris.md (Request-item example + 1 contract bullet)
NOTES:
- No STOP conditions hit: `created_at` is populated for these rows (test asserts non-null and equality with the ms value).
- `docs/api/openapi.json` was NOT touched: it records only generic `Success`/`Error` schemas for the `/hris/requests*` paths (verified lines 6069-6340), with no per-shape schema section, so per the plan the field is documented in `hris.md` only.
- openapi copy at `docs/api/hris.md:705` notes frontend types regenerate from openapi.json; since openapi carries no shape schema, no type regeneration is needed for this additive field.
- Commit `ad1c1ca` on branch `advisor/004-diajukan-at` (feat(hris) + Tests: line); did not push or open a PR, per plan. Did not touch `plans/README.md`, per reviewer override.
- Incidental observation (no action taken): every test in B2RequestTest emits a pre-existing `file_get_contents(...)` PHPUnit warning; unrelated to this change.
