STATUS: COMPLETE
STEPS:
- Step 1 (409 code matrix) — done. Grep hits: `HrisDivisiService::assertVersion`
  (`HrisDivisiService.php:251`) throws code `conflict`, consumed by ubah-shift
  (`HrisUbahShiftService.php:357`), koreksi (`HrisKoreksiAbsenService.php:334`),
  profil (`HrisProfilService.php:321`); punch decide throws `version_conflict`
  (`HrisQueueController.php:70`, asserted `B1DecisionTest.php:65`);
  coordination throws `version_conflict`; roster/pengumuman throw `conflict`.
  Decision per plan: request paths emit `version_conflict`; sibling flows
  untouched (no STOP: nothing to unify, request path is new code).
- Step 2 (thread `berubah`) — done. `decide`/`cancel` take `?int $berubah = null`
  (absent = old behavior); compared against the locked re-read, mismatch throws
  409 `version_conflict`. Controller validates nullable `berubah` (+ `version`
  alias, mirroring siblings) on decide and destroy. Verify: `php -l` exit 0 on
  both files ("No syntax errors detected").
- Step 3 (rejection note on DITOLAK) — done. Guard copied verbatim
  (`validation_failed` / `Penolakan wajib disertai catatan untuk kru.`) into
  `decideLocked` before the MENUNGGU branch, ordered after status-value check
  and before the version check (mirrors siblings: 422 input checks before
  409-version). Judgment call: did NOT add `required_if` in the controller —
  `$r->validate()` runs outside `run()`, so a controller validation failure
  bypasses the `{error:{code}}` envelope (base controller only maps
  `HrisError`) and would break the `error.code` assertion; all sibling
  controllers likewise keep nota/catatan nullable and let the service enforce.
- Step 4 (tests) — done. 3 new tests in `B2RequestTest.php`: stale decide on
  MENUNGGU_HRD → 409 `version_conflict` with first decision (DISETUJUI/acc)
  standing; cancel with stale `?berubah=` (query string, frontend-style) after
  the head step → 409; DITOLAK without nota → 422 `validation_failed` with the
  sibling message, row stays MENUNGGU. Verify: focused suite
  `Tests: 13 warnings (80 assertions)`, 0 failures/errors — warnings are the
  phpdotenv `/app/.env` missing-file notice (no .env by design; hits all 13
  tests incl. untouched ones, assertions all pass).
- Step 5 (docs) — done. `docs/api/hris.md` request rows now document nullable
  `berubah`, 409 `version_conflict`, 409 `already_decided`, and the DITOLAK
  nota rule. Verify: `pint --test` PASS on all 3 code/test files; `php -l`
  clean on the test file.
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Services/HrisRequestService.php (decide/decideLocked/cancel/cancelLocked + version compare)
- app/Modules/Hris/Http/V1/HrisRequestController.php (decide: nullable berubah/version; destroy: accept ?berubah=)
- tests/Feature/Hris/B2RequestTest.php (3 new tests)
- docs/api/hris.md (request endpoint docs)
NOTES:
- Commit `953ebbb` on branch `advisor/001-request-version`, not pushed (no
  upstream). `plans/README.md` untouched per dispatcher override.
- `CoreRecord::booted` auto-bumps `version` on every dirty save, so the first
  decider's write invalidates the second's token; the version check sits before
  the `already_decided` throw so a stale token on a decided row reports
  `version_conflict` (frontend-compatible) rather than `already_decided`.
- Existing no-`berubah` decide/cancel tests (8 pre-existing decide/cancel paths
  in the file) all still pass, confirming the additive/legacy-safe behavior.
