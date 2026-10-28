STATUS: STOPPED
STEPS:
- Step 1 (move verbatim): done. `hrisHoliday()` moved byte-identical from
  `tests/Feature/Hris/B2CalendarTest.php` to `tests/Feature/Hris/helpers.php`
  (placed after `hrisDate()`; added the matching
  `use App\Modules\Hris\Services\HrisCalendarService;` import, which the
  function body requires). Removed the function plus its now-unused import
  from `B2CalendarTest.php`. Verification: `php -l` clean on both files
  (via `docker run --rm -v <worktree>:/wt -w /wt php:8.4-cli php -l <file>`).
- Step 2 (prove the gate): PARTIAL.
  - `B2BalanceTest.php` single-file: 1 failed, 6 passed (38 assertions) —
    expected 7/7 NOT met (see STOPPED BECAUSE).
  - `B2CalendarTest.php` single-file: 5 passed (37 assertions), green.
  - Full folder `tests/Feature/Hris`: 335 passed (2505 assertions), green.
  - Pint: PASS 2 files (`helpers.php`, `B2CalendarTest.php`).
  - Baseline reproduced first on main checkout via `lm-php`: 2 failed /
    5 passed with `Call to undefined function hrisHoliday()`, matching the
    plan. Worktree runs used a `docker commit lm-php` image with the
    worktree mounted at /app (lm-php mounts the main checkout, so
    `docker exec lm-php` cannot test worktree code); same
    `DB_HOST=127.0.0.1 DB_PORT=3307 DB_PASSWORD=root DB_LEGACY_PASSWORD=root`
    overrides, host network.
STOPPED BECAUSE: Drift from excerpts (plan STOP condition). The plan's
premise — moving `hrisHoliday()` alone makes single-file
`B2BalanceTest.php` 7/7 — is contradicted by live code at 029c5a6:
`B2BalanceTest.php:129` also calls `hrisClearDefaultShift()`, which is
defined in `B1PunchTest.php:28` (with siblings `hrisPunch()` :22 and
`hrisSetDefaultShift()` :39; also used by `B1FleksibelTest.php:75,96`).
After the in-scope move the run fatals at line 129 with
`Call to undefined function hrisClearDefaultShift()` (6 passed / 1 failed).
Moving that helper is explicitly OUT of scope ("other helpers"), so per
"do not improvise" the gate cannot be closed by this plan as written.
No file-local-state issue with `hrisHoliday()` itself — its body uses only
the container (`app(HrisCalendarService::class)->save(..., 'test')`).
FILES CHANGED:
- tests/Feature/Hris/helpers.php (+8: import + `hrisHoliday()` verbatim)
- tests/Feature/Hris/B2CalendarTest.php (-6: function + now-unused import)
- Commit 43a5051 on branch advisor/000-red-gate (not pushed). Untracked
  worktree-only `.env` (APP_KEY only, git-ignored) created for test runs.
NOTES:
- Suggested follow-up: extend this plan (or a P1 follow-up) to move
  `hrisClearDefaultShift()` / `hrisSetDefaultShift()` (and audit the other
  per-file `hris*` helpers: `hrisPunch`, `hrisQueued`, `hrisRiwayat*`,
  `hrisPlantPunch`, `hrisSaldo`, `hrisRequest`, `hrisHadir`, `hrisSkorHadir`,
  `hrisKode*`, `hrisSplitDuaBlok`, `hrisPunchJam`, `hrisPdf/Docx/CvBase64`,
  `hrisSuperadmin`, `hrisTiketKeBar`, `hrisKontak`, `hrisCrewToken`) into
  `helpers.php`, since every one of them breaks some other file's
  single-file run the same way. Folder runs are unaffected (335 green)
  because Pest loads all files together.
- `plans/README.md` index intentionally left untouched per dispatch override.
