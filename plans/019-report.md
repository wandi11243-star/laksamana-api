# 019 Report — Refund/cancel danger-path pins

STATUS: COMPLETE

## Step 1 — Fixture recon (done)

All five branches located by symbol in the stacked worktree (line numbers
shifted vs the plan's citations — reconciled, logic untouched):

- (a) Expired-batch refill: `HrisBalanceService.php:268-270`
  (`$hangus < $today` → `tambahBulan($today, 3)`).
- (b) Second `kembalikan` replay: `HrisBalanceService.php:255-260`
  (idempotent hit on `PENGEMBALIAN` + prefix).
- (c) Writer-failure rollback: `HrisRequestService.php:366-376`
  (`gunakan` → `writeCells` throw → `kembalikan` → `jadwal_tulis_ditolak`).
- (d) `syncCutiJadwalLama` skip: `HrisRequestService.php:652-656`
  (`saldo_kurang` → `$terlewat[]`, continue).
- (e) `rekonsiliasiJadwal`: `HrisHarianService.php:120-156`.

Fixture needs confirmed: bar crew present in restored roster (no skips);
`HrisPengajuan` is `guarded = []` (direct DISETUJUI create OK);
`$this->mock(JadwalService::class)` seam confirmed via B1FleksibelTest.

## Step 2 — Five pins (done, all green, no production files touched)

- `B2BalanceTest`: `refunds an expired PH batch into a fresh three-month
  batch`; `replays a refund idempotently instead of paying twice`.
- `B2RequestTest`: `rolls back the deduction when the Jadwal cell write
  fails`; `skips legacy CUTI the balance cannot cover`.
- `RekapAbsensiTest`: `reports approved requests whose roster cells are
  missing`.

## Verification results

- Baseline (before edits), 3-file combined: 29 warnings, 0 failed.
- `php -l` on all 3 files: no syntax errors.
- Focused 3-file combined (after edits): 1 unrelated failure —
  `RekapAbsensiTest > keeps holidays as workdays…`, PDOException
  `SAVEPOINT trans2 does not exist` at
  `HrisImporKaryawanService.php:139` (the catch-path rollback masked the
  original error); plus 33 warnings.
- `RekapAbsensiTest.php` alone (re-run): 8 warnings, 0 failed.
- `B2RequestTest.php` alone: 16 warnings, 0 failed (incl. 2 new).
- 3-file combined re-run (once, no further looping): 34 warnings
  (194 assertions), 0 failed — earlier failure did not reproduce → flake.
- `pint --test` on 3 files: PASS.
- `git status`: only the 3 test files; committed as `6084f21`
  (`test(hris): pin refund and cancel danger paths` + `Tests:` line).
  Not pushed, per plan.

## Judgment calls / surprises

- (b) pinned at the ledger level (`kembalikan` replay returns identical
  row ids, single `PENGEMBALIAN` set, saldo restored) — request-level
  double-cancel 422s on the final-status guard, so the ledger replay is
  the faithful pin of the cited branch.
- (c): `HrisRequestService` has no `$ujiGagalTulis`-style hook (unlike
  `HrisUbahShiftService`), so the stub uses the `$this->mock(JadwalService)`
  seam (`saveCells` throws; `setting` returns the real blob for
  `shift->list()`). Discovery while writing: the failed approval's core
  transaction rolls back BOTH the `gunakan` deduction and the compensating
  `kembalikan`, so the test asserts saldo intact + zero `PENGAJUAN` usage
  rows (not a `PENGEMBALIAN` row) + `jadwal_tulis_ditolak` + status stays
  `MENUNGGU_HRD`.
- (e) placed in `RekapAbsensiTest.php` (the rekap file): direct-created
  `DISETUJUI` row + mocked `shiftRange → ['rows' => []]` +
  `rekonsiliasiJadwal('2026-11-03')` → `hilang` lists both dates.
- No STOP condition hit: no new test failed on current behavior; no cited
  file had moved; no drift beyond the stacked-base line shifts.
