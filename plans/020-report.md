# Report 020: Scope matrix + roster-notice characterization tests

STATUS: COMPLETE
STEPS:
- Step 1 (Fixture recon): done. Throwaway `ZzReconTest.php` (deleted before commit) confirmed all axes seedable, so no axis-STOP: heads map `bar:u-arif, kitchen:u-adit, floor:3 heads, cashier:u-safriandi, cleaning:headless`; `divisiUser` NONSHIFT for `u-andry/u-dwipa/u-admin`; `setKepala(kitchen, [u-adit, u-arif])` yields `headDivisi == [bar, kitchen]`; `ringkasan('2026-11')` returns `mulai 2026-10-20 / tenggat 2026-10-31` with zero pre-existing November cells; `PAGI/OFF` shift codes usable for bar.
- Step 2 (Write the matrix): done. New `tests/Feature/Hris/ScopeMatrixTest.php`, 22 tests / 276 assertions, `php artisan test` EXIT=0, 0 failures (25 warnings are the pre-existing missing-`.env` bootstrap noise, same signature as baseline `B1ScopeTest`). `php -l` clean, `php vendor/bin/pint --test` PASS (1 file).
- Neighbor suites (serial, shared MariaDB): `B1ScopeTest` 4 warnings/18 assertions, `B4PerhatianTest` 12/47, `RosterKelengkapanTest` 7/26, `RekapAbsensiTest` 7/32 — all 0 failures. `B2RequestTest` run 1: 1 failed (51.3s, environment stall); re-run once per protocol: EXIT=0, 10/10 pass — flake, not a regression (new file defines only `matriks*` helpers, touches no production code).
STOPPED BECAUSE: n/a
FILES CHANGED:
- tests/Feature/Hris/ScopeMatrixTest.php (new, 348 insertions; commit c2699db `test(hris): matriks lingkup dan tenggat pengingat roster`). `git status` clean; no production files touched.
NOTES:
- No STOP triggered: every pin passed on current behavior (stacked plan-012 resolver untouched). Three first-run failures were my test bugs, fixed in the matrix: (a) with roster down, `assertCanSee(head, foreign)` surfaces the `scopeUsers` 403 (`Hanya HR dan Kepala Divisi...`), not `assertCanSee`'s own message — pinned as such; (b/c) two tests used two HTTP identities, violating the harness's one-identity-per-test rule (guard caches first login) — split into single-identity tests.
- Reviewer heads-up (observation, not a failure): the `tgl >= mulai` guard in `HrisPerhatianService::untuk()` (lines 64-86) is true by construction — `mulai` derives from `target`, which derives from `tgl` — so there is no "before mulai = silent" case for `roster_bulan_depan`; the matrix pins mulai-day (info), post-tenggat (penting `Lewat tenggat...`), and selesai-skip instead. The before-startDay silence for the monthly announcement is already pinned in `RosterKelengkapanTest.php:78`.
- `plans/README.md` index intentionally not updated per dispatcher override.
