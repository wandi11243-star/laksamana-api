# Report 021: Audit/score volume tests (seeded bulk + query bounds)

STATUS: COMPLETE

## STEPS

- Step 1 (recon) — done.
  - Query-log pattern confirmed present elsewhere in suite: `DB::connection('core')->enableQueryLog/flushQueryLog/getQueryLog` in `tests/Feature/Menu/MenuPublicTest.php:112-119`, `tests/Feature/Dw/DwV1Test.php:342-354`, plus Promo/Campaign variants.
  - Seedable builders confirmed by code reading + probe run: direct `HrisWajah`/`HrisAudit` creates (nullable cols allow it), service `cekWajah`/`enrol`, `HrisKpiService::saveTemplate/saveRealisasi` (gate `kpiInputAktif`), `HrisScoreService::nilaiBawahan` as HR. Probe: u-dwipa division = `[nonshift]` (KPI-templateable), Akademi off-core with 13 published materials.
  - Drift check `git diff --stat 029c5a6..HEAD -- app/Modules/Hris/Services/HrisAttendanceService.php app/Modules/Hris/Services/HrisScoreService.php tests/Feature/Hris` showed only test-helper moves (helpers.php), no production drift.
- Step 2 (volume pins) — done. New `tests/Feature/Hris/B7VolumeTest.php`, 3 tests, all query-count bounds (no wall-clock):
  - `listFaces`: 8 faces + ~100 audits vs 16 faces + ~340 audits → query count identical (steady 3: 2 core + 1 legacy_account), cap ≤ 4; correctness (gagal_cek_7h per user, old-row/other-aksi/missing-cocok exclusion, nama fallback) asserted at both sizes.
  - `kalibrasi`: skewed 90×0.0 + 10×1.0 (n=100: p50=0.0 p90=0.0 p95=1.0 p99=1.0) vs 5× volume (n=500, same percentiles); model-lain group, >90d rows, null skor, missing model excluded. Count identical (steady 1), cap ≤ 2.
  - `hitung` six-component: formula kehadiran 25/ketepatan 15/kpi_tim 20/pelatihan 10/disiplin 15/penilaian 15; KPI Omzet 80 + Komplain TURUN 20/10 → kpi 65, penilaian 4.5 → 90; weighted skor/kelengkapan recomputed from outputs; 4 vs 10 punch days → count identical (steady 21: 13 core + 2 legacy_account + 3 legacy_akademi + 3 legacy_jadwal), cap ≤ 22.
  - Verification: full file 3× consecutive post-Pint runs → `Tests: 3 warnings (85 assertions)`, exit 0 each. The warnings verified (with `-v`) as the pre-existing environmental `file_get_contents(/app/.env)` notice (no .env in worktree per instructions; same on all existing tests). Combined run B7+B1WajahMulti+B3Score+B3Meal in one process → exit 0, 324 assertions, 0 failures (no helper-name collisions). `php -l` clean, `php vendor/bin/pint --test` PASS (one auto-fix: fully_qualified_strict_types).

STOPPED BECAUSE: n/a (no STOP condition met).

## FILES CHANGED

- `tests/Feature/Hris/B7VolumeTest.php` (new, 263 lines; committed `c2e95c0` on `advisor/021-volume-tests`, not pushed). No production files touched.

## NOTES

- Two apparent pin failures during authoring were both harness artifacts, proven by per-connection query dumps (temporary, removed): (1) reusing one service instance across measured calls hid the batched `namesByIds` query via the per-instance `namaCache` — fixed by resolving a fresh instance per measured call; (2) Eloquent skips UPDATE when recomputed data is unchanged, so the post-growth call logged +1 vs steady state — fixed by absorbing the update then comparing steady-vs-steady. Neither indicates a production N+1; `listFaces`/`kalibrasi`/`hitung` issue a fixed query set regardless of row volume.
- `plans/README.md` intentionally NOT updated (reviewer maintains the index, per dispatch instructions).
- Serial suite discipline kept: all runs serial, no unrelated failures observed; single unrelated-flake protocol not needed (no flakes in 3× runs).
