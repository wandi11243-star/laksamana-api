# Report 022: Deduplicate the request-flow triplets

STATUS: COMPLETE
STEPS:
- Step 1 (`s()` -> shared helper; checked App\Support, created `App\Support\Teks::s`): done. Replaced `self::s` with `Teks::s` and deleted the private copies in HrisRequestService, HrisUbahShiftService, HrisKoreksiAbsenService, HrisProfilService, HrisAttendanceService. php -l clean; focused suites green (see verification).
- Step 2a (`hangatkanNama`/`namaUser` -> `HrisRequestGuard` trait): done. Verbatim bodies moved to the trait; HrisRequestService and HrisAttendanceService use it (Request widens hangatkanNama private->public, no external callers existed). php -l clean; suites green; committed.
- Step 2b (`karyawanAktif`): done. Core `karyawanAktifInti($uid, $pesanUmum, $utamakanPesan)` in the trait; UbahShift/Koreksi wrappers pass 'Fitur ini hanya untuk karyawan aktif.', Profil wrapper passes 'Profil hanya untuk karyawan aktif.' (messages confirmed different, kept per flow as instructed). php -l clean; suites green; committed.
- Step 2c (`assertBolehPutus`): done. Core `assertBolehPutusInti` in the trait; UbahShift/Koreksi wrappers pass their exact labels ('ubah shift' vs 'koreksi absen'); shared self-decision message in core. php -l clean; suites green; committed.
- Step 2d (`antreanKepala`): done. Core `antreanKepalaInti($uid, $model, $statuses, $statusLanjutan)` in the trait, parameterized by model class + status consts (UbahShift: MENUNGGU+APPLYING with APPLYING resume branch; Koreksi: MENUNGGU only). Request (CUTI/PH/IZIN) keeps its own method (two-step head-then-HR authority via HrisLingkup is a different rule, not a parameter). php -l clean; suites green; committed.
- Step 2e (`defs`/`potret`): done. `defsInti`/`potretInti` in the trait; UbahShift call sites (4 defs, 4 potret incl. one at detail line ~632) switched, private twins deleted. KoreksiAbsen's `defs()` was verified DEAD (private, zero call sites) and deleted; KoreksiAbsen had no potret. Request's `potretSel` is a different helper (different signature), left alone. php -l clean; suites green; committed.
- Final: Pint `--test` on all 7 touched files: PASS (7 files). Working tree clean, 6 commits on `advisor/022-flow-triplets`, nothing pushed.
VERIFICATION (serial artisan runs, docker pattern from preamble):
- Baseline (pre-change): 46 warnings, 311 assertions, 0 failed.
- After Step 1, run 1: 2 failed / 44 warnings / 290 assertions (failing test names NOT captured — output was tail-truncated).
- After Step 1, run 2 (full re-run): 46 warnings, 311 assertions, 0 failed.
- After Step 1, run 3 (captured): 46 warnings, 311 assertions, 0 failed — matches baseline exactly.
- After Steps 2a/2b/2c/2d/2e: one green run each — 46 warnings, 311 assertions, 0 failed every time.
- No STOP condition triggered (no red suites attributable to the moves; message differences handled via wrappers as instructed).
FILES CHANGED (all in worktree /home/dwipapap/Projek/laksamana/wt-022, branch advisor/022-flow-triplets):
- NEW app/Support/Teks.php (shared trim-to-string `Teks::s`)
- NEW app/Modules/Hris/Services/HrisRequestGuard.php (trait: namaCache/namaUser/hangatkanNama, karyawanAktifInti, assertBolehPutusInti, antreanKepalaInti, defsInti/potretInti)
- MOD app/Modules/Hris/Services/HrisRequestService.php (Teks::s + trait, own antreanKepala kept)
- MOD app/Modules/Hris/Services/HrisUbahShiftService.php (Teks::s + trait + 4 wrappers)
- MOD app/Modules/Hris/Services/HrisKoreksiAbsenService.php (Teks::s + trait + 3 wrappers, dead defs() deleted)
- MOD app/Modules/Hris/Services/HrisProfilService.php (Teks::s + trait + karyawanAktif wrapper)
- MOD app/Modules/Hris/Services/HrisAttendanceService.php (Teks::s + trait; divisiUser/divisiCache untouched)
NOTES:
- Flake report: one post-change run showed 2 failures, then two consecutive full runs were green with baseline-identical counts (46 warnings / 311 assertions). `Teks::s` is referentially identical to the removed copies, so the single red run is judged environmental (timing/DB warmup), not a regression — but the failing test names were not captured, stated plainly.
- Judgment calls: (1) trait named `HrisRequestGuard` per plan (not an abstract base — services are final with divergent constructors); (2) shared string helper named `App\Support\Teks` (Indonesian-domain naming like `Divisi`/`Tim`) instead of `App\Support\Str` to avoid confusion with `Illuminate\Support\Str`, which two of the files already import; (3) `HrisKoreksiAbsenService::$shift` (HrisDivisiService-adjacent HrisShiftService prop) is now uninjected-unused since its only use was the dead `defs()` — left in place (removing it changes the DI signature; reviewer may follow up); (4) Request's `antreanKepala` intentionally NOT unified — different authority model.
- plans/README.md index left for reviewer per override instruction.
