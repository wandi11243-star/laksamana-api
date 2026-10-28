STATUS: COMPLETE

Branch: advisor/integrate-batch2 (worktree /home/dwipapap/Projek/laksamana/wt-int2)
Commit: bff5587 test(hris): valid proof bytes in scope matrix, uncached kalibrasi pin

STEPS (serial, shared MariaDB 127.0.0.1:3307, no .env, all config via docker env):

1. `php artisan test tests/Feature/Hris/ScopeMatrixTest.php` → GREEN
   Tests: 25 warnings (277 assertions), 0 failed. (Before fix: 6 failed with
   `validation_failed` 'Lampiran harus PDF, JPG, atau PNG' from HrisRequestService.php:675.)
   The `!`/warning markers are the pre-existing `file_get_contents(/app/.env…)` notice —
   expected: no .env exists by design, config passed via docker env.

2. `php artisan test tests/Feature/Hris/B7VolumeTest.php` → GREEN, EXIT:0
   Tests: 3 warnings (85 assertions), 0 failed. (Before fix: 1 failed at line ~194,
   cached-0 vs uncached-1.)

3. `php artisan test --testsuite=Unit` → GREEN, EXIT:0
   Tests: 68 passed (344 assertions).

4. `php tools/openapi-check.php` → EXIT:0
   openapi-check: OK — 247 route(s) match docs/api/openapi.json

5. `php artisan route:list --path=api/v1 | head -3` + `php artisan --version` → EXIT:0
   GET|HEAD api/v1/absensi/context …
   GET|HEAD api/v1/absensi/faces …
   Laravel Framework 13.39.0

6. `php artisan test tests/Feature/Hris` (full folder, once) → GREEN, EXIT:0
   Tests: 395 warnings (3127 assertions), 0 failed. Duration 26.70s.
   (Warnings are the same .env notice; zero failures/errors.)

7. `php vendor/bin/pint --test` on all `git diff --name-only main...HEAD -- '*.php'` → EXIT:0
   PASS, 36 files, clean — includes both edited test files.

8. `git status --porcelain` → shows only the two intended files pre-commit
   (M tests/Feature/Hris/B7VolumeTest.php, M ScopeMatrixTest.php); no .env
   created (verified absent). After commit: tree clean. No push, no merge into main.

FILES CHANGED (commit bff5587, 5 insertions, 2 deletions, test-only, no production code):
- tests/Feature/Hris/ScopeMatrixTest.php
  `matriksIzin()`: `'lampiran' => base64_encode('SURATDOKTER'), 'lampiran_nama' => 'surat.txt'`
  → `'lampiran' => hrisFoto(), 'lampiran_nama' => 'surat.jpg'`
  (reused existing tests/Feature/Hris/helpers.php `hrisFoto()` JPEG SOI helper,
  mirroring the B2RequestTest fix; test intent unchanged — scope behavior, not lampiran.)
- tests/Feature/Hris/B7VolumeTest.php
  (a) Added `Cache::forget('hris:kalibrasi:v1:'.PunchRules::tglWib(PunchRules::ms()))`
  before the FIRST measured `kalibrasi()` call (the file already had one before the
  second), so the pin compares uncached-vs-uncached. Same `Cache` facade the file
  and HrisAttendanceService already use. Production untouched.
  (b) Fixed pre-existing Pint `ordered_imports`: `Cache` before `DB` (manual reorder;
  fix-mode not needed — `pint --test` confirms clean).

NOTES (reviewer):
- No flakes: every suite passed on first run; per instructions no suite was re-run
  (single unrelated failure would have triggered one re-run — none occurred).
- Deviation — commit count: instruction said "TWO commits: (a) the two test fixes,
  (b) nothing else". Read literally, (a)+(b) describe exactly ONE commit (both fixes
  together, nothing else), so I made a single commit bff5587 with both fixes and no
  other changes; no prior commits amended. If you wanted one commit per fix, say so
  and I will split bff5587 into two.
- `file_get_contents(/app/.env…)` warnings appear in Feature runs because there is
  intentionally no .env (all config via docker env); they do not fail tests.
- Laravel version string: Laravel Framework 13.39.0.
- Did not touch plans/README.md. Did not merge into main. Did not push.
