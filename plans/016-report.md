# 016 Report — Prefetch the rekap month

STATUS: COMPLETE

## Steps

- Step 1 (golden first, unmodified service): wrote `pins the rekap month
  across all status kinds (golden)` in `tests/Feature/Hris/RekapAbsensiTest.php`
  covering ALFA / TELAT (15') / HADIR / CUTI / IZIN / PH / LIBUR (OFF) /
  TIDAK_LENGKAP (SPLIT partial) / BELUM_DIJADWALKAN / overnight MALAM HADIR
  (22:05) plus holiday-stays-workday for roster crew, for one fixed bar crew
  in 2026-09 with totals pinned
  (`hadir 4, telat 1, tidak_lengkap 1, alfa 2, cuti/ph/izin/libur 1,
  belum_dijadwalkan 20, akan_datang 0, telat_menit 15`).
  Verification: `php artisan test ... --filter="pins the rekap month"` green
  on the unmodified service (1 warning — the pre-existing `.env`
  `file_get_contents` notice every test in this file also emits — 38
  assertions). Committed alone as `37dad58`.
- Step 2 (prefetch): replaced the per-cell `attendance->shiftFor()` (one-day
  `shiftRange` + `defaultShift` chain + `blokKode` setting re-read per cell)
  with one month `shiftRange('', dari, sampai)` into an in-memory `u|d` map
  (first row wins), one `setting()` read for block defs + `shiftKru`, and a
  `bawaanBulan()` helper mirroring `defaultShift` (kantor `shift_bawaan`
  from the already-loaded Karyawan row, then `shiftKru`; shift-Divisi → null;
  throwing `divisiUser` → false). Names pre-warm reused from the stacked
  015 base (untouched). Per-day status logic below the lookup is
  byte-identical. Verification: `php -l` clean on both files; full
  `RekapAbsensiTest.php` green after the change — 8 tests, 70 assertions,
  warnings only (same `.env` notice as the pre-change baseline run);
  golden unmodified and still green (proves byte-identical output).
  `grep` on the service: zero `shiftFor` calls remain, exactly one
  `shiftRange` (the month query); `userById` remains only in the
  best-effort `namaUser()` fallback behind the pre-warmed cache (015 idiom).
  `pint --test` on both files: PASS. Committed as `89530b7`.

STOPPED BECAUSE: n/a — no STOP condition hit. No status cell differed;
no `u|d` divisi edge appeared (key carries no divisi); no drift from the
excerpts beyond the stacked-base shifts (names pre-warm already present,
reused as instructed).

## Files changed

- `tests/Feature/Hris/RekapAbsensiTest.php` (+59, commit `37dad58`) — golden test only.
- `app/Modules/Hris/Services/HrisRekapAbsensiService.php` (+94/−1, commit `89530b7`)
  — month `shiftRange` map + `bawaanBulan()` + `Divisi`/`JsonDoc` imports.

## Notes

- `shape()` per MASUK (lateness) intentionally kept — out of scope; names/divisi
  inside it already hit the pre-warmed/memoized caches.
- Degraded mode: an unreadable month roster yields `false` per cell, matching
  `shiftFor`'s per-cell catch (no per-cell fallback call needed or kept).
- Minor robustness delta, unreachable in green path: the old per-miss
  `Karyawan::value('shift_bawaan')` query (outside `defaultShift`'s try, so a
  throw would 500) now reads the already-loaded row; same values in-request.
- Ran suites serially, one suite at a time; no test failed, so no flake
  re-run was needed. Per plan, only the Rekap module file was run (no full
  Hris suite). `plans/README.md` untouched per reviewer override. No push.
