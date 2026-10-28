# Report 015: Batch the hot read paths

STATUS: COMPLETE

## Steps

- Step 1 (roster memo + names prefetch):
  - done. `php -l` clean on all 7 touched files (php:8.4-cli).
  - B2RequestTest green (10 warnings, 64 assertions — identical warnings on clean baseline, pre-existing `.env` warning style).
  - B3ScoreTest green (7 warnings, 35 assertions); B3KpiTest green (6 warnings, 38 assertions); RekapAbsensiTest green (7 warnings, 32 assertions); B3MealTest green (8 warnings, 55 assertions); B1ScopeTest green (4 warnings, 18 assertions).
  - Pint `--test` PASS on all Step-1 files.
  - Committed as 2 commits: `a1955e3` (roster/divisi memo + antreanKepala single scan), `ef950f5` (names prewarm in score/disiplin/rekap/meal).
- Step 2 (FIFO aggregate):
  - done. `php -l` + Pint PASS on HrisBalanceService.
  - B2BalanceTest green (7 warnings, 43 assertions); B2RequestTest re-run green (64 assertions, covers gunakan/kembalikan paths).
  - Committed as `005168d` (GROUP BY remainder in batchFIFO/hanguskan, batch prefetch in kembalikan).
- Step 3 (full gate):
  - done. Pint `--test` PASS, 8 files. Combined 6-suite run green: 45 warnings, 267 assertions, 0 failed (final run; 13 of 14 combined runs green overall — see Notes).
  - Query-count deltas measured with a temporary DB::listen probe (file deleted afterwards), baseline (056b714 services) vs branch:
    - score list, 5 rows: 8 -> 3
    - disiplin list, 5 rows: 7 -> 2
    - meal pratinjau, 3 users: 26 -> 24 (3x namaOf -> 1x namesByIds; gradeOf shares the cached row)
    - batchFIFO, 4 earns: 5 -> 2
    - hanguskan, 3 expired batches: 10 -> 8 (per-batch idempotency checks unchanged)
    - kembalikan, 3 usage rows: 15 -> 13 (3x find -> 1x whereIn)
    - antreanKepala / roster memo: 0 query delta — Sesi::roster() verified already per-request cached, divisiUser was in-memory; win is CPU-only (N Divisi::resolve -> 1 per uid; roster re-scan per divisionMemberIds call -> memoized per me-id).

## STOPPED BECAUSE

N/A (not stopped; no STOP condition triggered).

## FILES CHANGED

- app/Modules/Jadwal/Services/JadwalService.php (divisiCache + rosterDivisiCache memo)
- app/Modules/Hris/Services/HrisLingkup.php (divisionMemberIds memo per me-id)
- app/Modules/Hris/Services/HrisRequestService.php (antreanKepala builds divisi map from one cached roster scan, per-row fallback preserved)
- app/Modules/Hris/Services/HrisScoreService.php (namaCache + hangatkanNama, list prewarm, shape uses cache)
- app/Modules/Hris/Services/HrisDisiplinService.php (same pattern)
- app/Modules/Hris/Services/HrisRekapAbsensiService.php (same pattern)
- app/Modules/Hris/Services/HrisMealService.php (namaCache + barisUser row cache shared by gradeOf/namaOf; prewarm in pratinjau/kunci/rekap-terkunci)
- app/Modules/Hris/Services/HrisBalanceService.php (GROUP BY remainder aggregate in batchFIFO/hanguskan; batch expiry prefetch in kembalikan)
- 3 commits on advisor/015-read-batching: a1955e3, ef950f5, 005168d. No push.

## NOTES

- Sesi::roster() is already per-request cached (Sesi.php:98-110) — verified first, dropped that sub-bullet per the plan, noted here.
- No dedicated disiplin test file exists; B3KpiTest (uses DisiplinService::create) included in the gate as the disiplin-adjacent suite.
- One transient combined-run failure: the first combined 6-suite run reported "1 failed, 44 warnings (254 assertions)"; the failing test name was not captured. It never reproduced in 13 subsequent combined runs on the branch (all 45 warnings/267 assertions green) nor in 4 combined runs on the clean baseline. Individual suites were green throughout. Suspected shared-MariaDB contention (the DB host is shared across worktrees), not a value/order change — all suites assert identical payloads and pass consistently.
- Behavioral equivalence checked by code review per hunk: warmed-name fallback values match the original per-row expressions exactly (including empty-name/unknown-user edges); FIFO ordering, hangus keys, thresholds, and idempotency logic untouched; sisaBatch() kept as a public method.
