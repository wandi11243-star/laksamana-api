# Plan 023 report — Split HrisAttendanceService (characterization first)

STATUS: COMPLETE

## Baseline (Step 0, unmodified tree)

- `php artisan test B1PunchTest B1RiwayatTest B1FaceCekTest` → **Tests: 24 warnings (229 assertions), exit 0, 0 failed**.
  Warnings are the pre-existing `file_get_contents(/app/.env)` noise (worktree has no
  `.env` by design; config comes from docker env). No red baseline; proceeded.
- Drift note: worktree file is 1731 lines vs plan's 1651 (base contains
  `c33a372` perf batching + helper moves on top of `029c5a6`). Expected per
  dispatch; reconciled by reading live code. All moves verified against the
  live file, not the plan excerpts.

## Step 1 — characterization tests (new, green on unmodified code)

Commit `12a75a0`. After adding: `Tests: 36 warnings (346 assertions)`, exit 0.
- B1PunchTest: `punches()` list ≡ per-row `shape()` (prefetch seam); meToday
  bootstrap after enrol + MASUK (keys, wajah flags, target/bolehPulang/targetAsal).
- B1DecisionTest: queue longest-waiting-first across two crew; curiga served
  only when asked (`queue`/`punches` denganCuriga gate, AKURASI_JANGGAL case).
- B1FaceCekTest: listFaces/cekLog/kalibrasi after match + mismatch
  (jumlah_descriptor 1, gagal_cek_7h 1, log newest-first, percentile ordering).
- B1RiwayatTest: month-map shift snapshot ≡ `shiftFor` on a kerja day
  (kode PAGI, sumber JADWAL), rosterTakTerbaca false.

## Step 2 — extraction (one commit per unit, suites green after every commit)

| commit | unit | suites after commit |
|---|---|---|
| `3956ade` | Support (names, MASUK-prefetch, shape/info, photos, descriptor cleaners) | 36 warnings / 346 asserts, exit 0 |
| `31abefa` | Shifts (shiftFor, petaShiftSebulan, jadwal*, blokKode) | same, exit 0 |
| `79f8a2b` | Faces (enrol, tambahWajah, reset, listFaces, cekLog, kalibrasi, cekWajah) | same, exit 0 |
| `7ced1e5` | Punches (recordPunch, lokasi CRUD/import, curiga, timpaPulang) | same, exit 0 |
| `742ecef` | Queues (decide, punches, queue, punchPhotoPath) | same, exit 0 |
| `62e884a` | Riwayat (riwayat, bentukRiwayat, meToday) → façade is composition only | same, exit 0 |

- Method-body proof: normalized diff of every moved method (original vs new,
  delegation renames applied) is empty except intended wiring.
- One real slip caught by the diff + suites: dropped `?? ''` on
  `$jendela['mulai']/$jendela['selesai']` in `targetDurasiMenit` (500 on
  shift-less MASUK). Fixed; suites re-greened before committing.
- One intentional micro-addition: `Support::resetMasukSiap()` replacing the
  inline `$this->masukSiap = null` reset (same shared-state reset, keeps the
  prefetch working through the façade).
- Public API of the façade verified identical to `029c5a6` (27 methods incl.
  statics `storePhoto/deletePhoto/bersihkanDeskriptor`; `siapkanMasuk` was
  private and now lives on Support — no external callers exist).
- `php -l` clean on all 7 files; `pint --test` PASS (11 files incl. tests).

## Step 3 — full gate

- All 12 B1* suites: **126 warnings (1216 assertions), exit 0, 0 failed**.
- 10 further suites touching the service/helpers (B2Balance, B2Calendar,
  B3Meal, B3Score, B4Perhatian, E3ShiftBlok, E4Roster, HrisProjection,
  HrisPulangAktor, JadwalResmi): **69 warnings (454 assertions), exit 0**.
- KoreksiAbsen + RekapAbsensi (façade `shiftFor`/`shape` consumers):
  **18 warnings (106 assertions), exit 0**.
- One failure found and fixed in gate: B1FleksibelTest `kolomInfo` reflection
  (test reached into the moved private). Minimal in-scope adaptation in
  `0114cb2` — forces the flag on the support instance wired into the service.
  No production code changed for it; asserts unchanged.

## Files changed (worktree branch `advisor/023-attendance-split`, not pushed)

- New: `HrisAttendanceSupport.php` (385), `HrisAttendanceShifts.php` (227),
  `HrisAttendanceFaces.php` (419), `HrisAttendancePunches.php` (428),
  `HrisAttendanceQueues.php` (110), `HrisAttendanceRiwayat.php` (278).
- Rewritten: `HrisAttendanceService.php` (1731 → 218 lines, composition only).
- Tests: B1PunchTest, B1DecisionTest, B1FaceCekTest, B1RiwayatTest (new cases);
  B1FleksibelTest (reflection follows the move).
- `plans/README.md` NOT updated per reviewer instruction.

## Notes for reviewer

- Intermediate per-unit commits were assembled mechanically; each was
  php -l + suite-verified before committing (identical 36/346 line each time).
- The `?? ''` incident is evidence the characterization net works: the
  prefetch-equivalence and meToday tests failed loudly on the slip.
- Future attendance work belongs in the units; reviewers should reject new
  concerns in the composition root (per plan maintenance note).
