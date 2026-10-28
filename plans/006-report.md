STATUS: COMPLETE

STEPS
1. Allowlist + magic-byte check in `storeLampiran` (`app/Modules/Hris/Services/HrisRequestService.php:582-625`): `LAMPIRAN_MIME` allows only `application/pdf`/`image/jpeg`/`image/png`, sniffed from decoded bytes via `finfo(FILEINFO_MIME_TYPE)` — the data-URL header is now ignored entirely (previously trusted, defaulting to `.bin`). Others rejected with `validation_failed` / `Lampiran harus PDF, JPG, atau PNG.` (Indonesian, matches sibling `Lampiran tidak valid…` wording). 10 MB cap kept; stored extension now `.pdf`/`.jpg`/`.png` instead of `.bin`; stored mime is the sniffed value.
2. Pending-attachment quota: `MAKS_LAMPIRAN_MENUNGGU = 10` — counts the user's `MENUNGGU`/`MENUNGGU_HRD` requests with `lampiran_path` before storing; 11th rejected with `validation_failed` / quota message. Documented in the code comment above the constants: 10 files × 10 MB = max ~100 MB dangling blobs per user; normal crew have 1–2 pending, cancellation deletes the blob so quota frees up.
3. Fixture corrections per ruling: `B2RequestTest.php:56` and `B4PerhatianTest.php:182` `base64_encode('SURATDOKTER')` → `hrisFoto()` (JPEG SOI magic) + `.jpg` name; test intent (valid proof accepted) unchanged.
4. New tests in `B2RequestTest.php`: (a) HTML bytes with `data:image/jpeg` header → 422 + allowlist message; MZ/exe bytes with `data:application/pdf` header → 422; (b) 10 pending attachments then 11th → 422 + quota message; (c) jpeg (`hrisFoto()`), 1×1 PNG, `%PDF-` stub all accepted.

Verification (serial, docker env per dispatch, no .env):
- `php -l` on all 3 changed files: clean (3× "No syntax errors detected").
- `php vendor/bin/pint --test` on all 3 files: PASS, 3 files.
- `php artisan test tests/Feature/Hris/B2RequestTest.php`: 17 tests, 124 assertions, 0 failures (17 "warnings" are only `file_get_contents(/app/.env)` noise — no .env exists by design; confirmed via --display-warnings).
- `php artisan test tests/Feature/Hris/B4PerhatianTest.php`: 12 tests, 47 assertions, 0 failures (same .env warnings only).
- `php artisan test tests/Feature/Hris/HrisProjectionTest.php` (other `lampiran` user, STOP-condition check): 6 tests, 23 assertions, 0 failures.
- No flakes observed; no re-runs needed. Committed as `edd522b` on `advisor/006-attachment-allowlist`; not pushed.

FILES CHANGED
- `app/Modules/Hris/Services/HrisRequestService.php` (allowlist, quota, `storeLampiran` gains `$uid` param; sole caller `create()` updated)
- `tests/Feature/Hris/B2RequestTest.php` (fixture fix + 3 new tests)
- `tests/Feature/Hris/B4PerhatianTest.php` (fixture fix, 1 line)

NOTES
- The worktree already contained uncommitted edits matching this plan on arrival (branch HEAD was still `9683c6b`); I reviewed them against the plan + ruling, verified sibling message wording and the single `storeLampiran` caller, ran all verifications above, then committed. No drift from the plan's excerpts (service `:562-587` + controller `:50-57` matched). No other fixture uses non-allowlist proof bytes (grep for `lampiran' => base64_encode` / `SURATDOKTER` across tests: only the new PDF stub + fixed fixtures).
- Quota counts only non-final (`MENUNGGU`, `MENUNGGU_HRD`) requests with blobs; `cancel()` already nulls `lampiran_path` + deletes the file, so quota is self-freeing.
