# Report 032: Ledger correctable (row adjust + dry-run import)

STATUS: COMPLETE

## Inherited state found

Worktree `wt-032`, branch `advisor/032-ledger-correctable`, had 4 files with
uncommitted changes from the previous worker (Steps 1+2 code-complete, Step 3
docs missing):

- `app/Modules/Hris/Services/HrisBalanceService.php` — `koreksiKedaluwarsa()`
  with FIFO-ordering guard (`urutanFifo` preview comparison), `impor()` with
  `coba` rollback (mirrors `HrisImporKaryawanService::impor` transaction shape),
  `imporBaris()`, `parseFile()` (mirrors `HrisCalendarService::parseFile`)
- `app/Modules/Hris/Http/V1/HrisBalanceController.php` — `koreksiKedaluwarsa`
  + `import` actions (rows-or-file shape mirrors `HrisCalendarController`)
- `app/Modules/Hris/routes/v1.php` — `POST balances/koreksi-kedaluwarsa`,
  `POST balances/import`
- `tests/Feature/Hris/B2BalanceTest.php` — 5 new tests (correct-before-use,
  refuse-history-rewrite, PH-earn-only guards, crew 403, dry-run preview/apply)

No STOP condition triggered: FIFO is preserved without re-deriving history
(the guard refuses rank-changing edits on consumed batches and tells HR to use
a delta adjust instead); the calendar-import pattern transferred via the
plan's allowed `coba`-flag branch (single endpoint, rows-or-file shape from
calendar + `--coba` rollback semantics from `hris:impor-karyawan`); no drift
beyond the stacked base (diff vs `029c5a6` touches only plan-scope files).

## What I added

- `docs/api/hris.md` — 2 table rows (both endpoints) + 1 bullet on the
  metadata-only/FIFO-rank guardrail.
- `docs/api/openapi.json` — 2 paths (`balances/koreksi-kedaluwarsa` with
  `mutasi_id`+`catatan` requestBody, `balances/import` mirroring
  `calendar/import`), since the file records the sibling balance paths.
- Fix: removed unused `$catatan` closure capture in `koreksiKedaluwarsa()`
  (Pint `lambda_not_used_import`; pre-existing file was Pint-clean).
- Committed everything as `f5edcd2` on `advisor/032-ledger-correctable`
  (style `feat(hris): …` with `Tests:` line). No push, per instructions.

## Verification (serial, shared MariaDB)

1. Focused suite (before docs edits):
   `docker run … lm-php-api:verify php artisan test tests/Feature/Hris/B2BalanceTest.php`
   → `Tests: 15 warnings (100 assertions)` — all 15 pass (10 pre-existing + 5
   new). The `!`/warning marks are pre-existing `.env`-absent harness noise
   (`file_get_contents(/app/.env)`), present on every test incl. old ones.
2. `php -l` on service + controller → no syntax errors.
3. `php vendor/bin/pint --test` on 4 touched PHP files → FAIL (1 pre-existing-
   file-clean issue in new code) → fixed → PASS (4 files).
4. Focused suite re-run after fix → `Tests: 15 warnings (100 assertions)`,
   all pass.
5. `php artisan route:list --path=api/v1/hris/balances` → 6 routes incl. both
   new POSTs; openapi.json `balances/*` set matches live routes exactly.

No flakes observed; no test re-runs needed beyond the post-fix confirmation.

## Done criteria

- [x] Wrong-expiry correctable per-row with guardrails (PH-earn-only, reason
      required, expiry ≥ earn date, FIFO-rank guard on consumed batches)
- [x] Import dry-run proven (preview writes nothing, apply writes exactly the
      previewed rows, repeat skips by `kunci`)
- [x] Invariants pinned (saldo == Σ rows, ordering preserved, FIFO result
      follows corrected order for unaffected batches)
- [x] Docs updated (`docs/api/hris.md` + `openapi.json`)
- [ ] `plans/README.md` status row — left untouched per dispatch instructions
      (reviewer maintains the index)
