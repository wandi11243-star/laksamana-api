STATUS: COMPLETE
STEPS:
- Step 1 (Add consts + replace) — done.
  - `grep -rn "'MENUNGGU" app/Modules/Hris/Services/HrisRequestService.php` → no matches (exit 1). Plan verification passes.
  - `php -l` on both touched files → "No syntax errors detected" on both.
  - `php vendor/bin/pint --test` on both files → PASS, 2 files.
  - `php artisan test tests/Feature/Hris/B2RequestTest.php tests/Feature/Hris/B1DecisionTest.php` → 20 passed, 122 assertions, 0 failures; 20 warnings, all `file_get_contents(/app/.env)` noise.
  - Pre-existing check: same suite on stashed (pristine) base → 14 warnings / 87 assertions on B2RequestTest alone, 0 failures — warnings are environmental (worktree has no .env per task constraints), not a regression.
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Models/HrisPengajuan.php (added MENUNGGU, MENUNGGU_HRD, DISETUJUI, DITOLAK, DIBATALKAN consts, sibling style)
- app/Modules/Hris/Services/HrisRequestService.php (12 lines switched to consts; commit 0acd4d5, branch advisor/011-status-consts, not pushed)
NOTES:
- No STOP condition hit: no status literal is built dynamically (all plain literals in comparisons/assignments/fills).
- Deliberately left two literals untouched: (1) line 260 prose note 'pembatalan HR atas pengajuan DISETUJUI' — human-readable sentence, not a status value; (2) line 623 `listRequests(['status' => ['DISETUJUI']])` — filters the legacy `jadwal_pengajuan` table's own status column (different domain; const-ifying with HrisPengajuan::DISETUJUI would couple the wrong vocabulary). The plan's literal count of "12" matches the 12 replaced lines exactly.
- Count drift vs plan ("12 literals") reconciled: 17 literal tokens across exactly those 12 lines; no structural drift from the stacked base.
- Did not update plans/README.md per reviewer override.
