# Plan 017 report: bound crew-surface reads

STATUS: COMPLETE
STEPS:
- Step 0 baseline (unmodified tree): 7 focused suites green — B1RiwayatTest 6 warnings (79 assertions), B1WajahMultiTest 22 warnings (149), B1PunchTest 12 warnings (115), B1FleksibelTest 12 warnings (89), B4PerhatianTest 12 warnings (47), JadwalResmiTest 7 warnings (76), KoreksiAbsenTest 11 warnings (74). Warnings are pre-existing env noise (missing /app/.env); zero failures. Proceeded.
- riwayat: added petaShiftSebulan() (one shiftRange for the month + one defaultShift, block memoized per distinct code); loop reads the map. B1RiwayatTest green, counts identical.
- meToday: sisaKemarin 2 queries -> 1 (one 7-day MASUK+PULANG fetch, same newest-open-MASUK logic); wajahTerdaftar+wajahJumlah from one AKTIF row (was exists+first); locations() selects only shaped columns. All meToday-covering suites green, counts identical.
- listFaces: audit 7-day scan narrowed with whereIn(ref_id, enrolled AKTIF user_ids); window and gagal_cek_7h logic unchanged. B1WajahMultiTest green, counts identical.
- kalibrasi: Cache::remember per WIB day (key hris:kalibrasi:v1:<tgl>, TTL 26h). Chose daily cache over DB aggregation: exact percentiles in SQL need JSON extraction + window functions in driver-locked raw SQL while still scanning the same rows; kalibrasi feeds only the HR reference screen (sole caller HrisFaceController::kalibrasi), no decision path reads it. Only caller verified via grep.
- Full gate: 12 suites (7 focused + B1BuktiWajahTest 14w/77a, B1EnrolTest 9w/45a, B1FaceCekTest 6w/35a, HrisProjectionTest 6w/23a, Core/AbsensiOnCoreTest 8w/55a) all green, counts identical to baseline; php -l clean; Pint --test PASS (after two style-only fixes: docblock spacing, blank line before continue).
- plans/README.md NOT updated (reviewer maintains the index, per dispatch instructions).
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Services/HrisAttendanceService.php (only file; +122/-42, committed as c33a372 on advisor/017-crew-reads, not pushed)
NOTES:
- Per-method query counts (MariaDB): riwayat before ~31x(1 roster + 1 setting via blokKode + [1 setting + 1 karyawan via defaultShift on empty days]) -> after 1 roster + 1 setting + 1 karyawan-equivalent (defaultShift once) + 1 setting per distinct shift code. meToday sisaKemarin 2Q->1Q; faces 2Q->1Q; locations same 1 query, narrower columns. listFaces: 1 face query + 1 audit query restricted to enrolled ref_ids (was: unrestricted 7-day audit scan first). kalibrasi: 90-day scan at most once per WIB day (was: every call).
- Deliberately untouched: jadwalLayar/jadwalUntukMasuk/jadwalUntukPulang (shared with the punch write path — changing them could alter queue/status decisions); public faceEnrolled()/faceCount()/shiftFor()/locations() signatures and behavior (other callers, incl. write paths, unchanged).
- Known semantic edge, accepted: if the roster fails mid-month, the month map returns false for all days (rosterTakTerbaca=true); previously a transient blip affected only in-flight days. Under total roster outage both behave identically, and the flag honestly reports the state. No test covers partial failure.
- No new volume test added (existing suites pin outputs; the kalibrasi single-call test passes through the day-keyed cache deterministically under frozen test time). Suggested reviewer check: audit-adjacent reads stay explicitly windowed.
