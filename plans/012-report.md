# Plan 012 report: Single head-resolver for HRIS queues and scopes

## Verdict

Implemented and committed on branch `advisor/012-head-resolver` as `90cea07`
(stacked on `advisor/010`; base `029c5a6`). One mid-execution queue
mis-route was caught by the suite, root-caused, fixed, and re-verified —
details below. Full Hris folder suite green at the end.

## Step 1 — key mapping (mapping note, no STOP)

Codes↔ids map 1:1 through `hris_divisi`: `kode` is UNIQUE (migration
`2026_10_20_090000`), canonical shift kodes are `bar, kitchen, floor,
cashier, cleaning` (`HrisMasterBawaan::DIVISI_SHIFT`), and the live
jadwal blob holds `{bar:[u-arif], kitchen:[u-adit],
floor:[u-mella,u-rizkiarnold,u-devi], cashier:[u-safriandi]}` — every blob
kode has (or is guaranteed) a matching `hris_divisi` row. No mismatch
table was needed, so no owner callout.

One finding that matters for the follow-up audit: the code population
does NOT depend on `hris_divisi` rows existing. Shift heads live in the
jadwal blob keyed by kode; the id view additionally needs the `hris_divisi`
row as the kode↔id join. On a fresh core (or any context where
`HrisMasterBawaan::pastikan()` never ran) the unified derivation would
drop real blob heads. The resolver therefore calls `pastikan()` itself at
the top of the single read (idempotent by design; `HrisMasterBawaan` was
already an injected dependency of `HrisDivisiService`).

Related known residual (not touched, out of scope): on a core-identity
backend (#44) `HeadDirectory` reads core `kepala_divisi` while this
resolver reads hris tables + jadwal blob — already divergent before this
change; unification picks the hris tables as the single source. The
core-cutover audit should confirm which store wins there.
`OfficeAccess::headMap/isHead/headDivisi` (global access control, whoami
payload) still delegates to `Support\Divisi` and was deliberately not
moved. `HrisRequestService::assertHeadStep` keeps its
`jadwal->divHasHead($div)` no-head check as-is.

## Step 2 — single resolver, delegate both paths

`HrisDivisiService` extended (no new class — it already owned the id map
and injected both stores plus bawaan):

- `petaDua()` (private): one bounded read — `bawaan->pastikan()`, one
  `hris_divisi` query, one blob read via new
  `HrisJadwalSinkron::kepalaSemua()`, one `hris_divisi_kepala` query —
  projected into `ids` (userId → [divisi id…], byte-identical order and
  content to the old per-Divisi loop, verified by reasoning: same row
  order, same per-divisi head order) and `kodes` (userId → [divisi kode…]).
- `petaKepala()` (signature kept) delegates to the ids view; new
  `petaKepalaKode()` exposes the kode view; `butuhHr()` unchanged in logic,
  sourced from the single read; new `butuhHrPemohon()` (one Karyawan
  lookup + policy) and `assertBolehPutus($uid, $pemohonUserId, $hrAdmin,
  $apa)` — one policy, `$apa` = `koreksi absen` / `ubah shift`, reproducing
  all three error strings byte-identically (verified by diff inspection).
- `HrisLingkup::isHead/headDivisi` delegate to `petaKepalaKode()`
  (constructor dep `Divisi` replaced with `HrisDivisiService`; no manual
  constructions exist, all DI).
- Both `assertBolehPutus` copies (`HrisKoreksiAbsenService:460`,
  `HrisUbahShiftService:411`) replaced by one-line delegates; both private
  `butuhHr(row)` copies replaced by `butuhHrPemohon` (one-line bodies
  kept at the call sites' service level, duplicated query logic deleted).
- `kepala()` per-Divisi accessor intentionally kept as-is (used by
  `shape/pemutus/kelola/delete-guard`; not a parallel map).

Mid-execution mis-route (STOP-class, recovered): the first version of
`petaDua()` lacked `pastikan()`, so on a core without seeded shift rows
`HrisLingkup` lost blob heads — `B1ScopeTest` failed 2 tests (u-arif got
200 instead of 403 on a foreign scope, 403 instead of 200 on `/queue`).
Root cause confirmed (Path A never needed `hris_divisi` rows; the unified
read did), fixed by guaranteeing the seed precondition inside the single
read, re-verified green. No hunk was reverted because the mapping itself
is 1:1 — the failure was a missing precondition, not a mismatch.

Behavioral alignment note (intended by the plan's delegation order, not
pinned by any test): a kantor-divisi head (recorded only in
`hris_divisi_kepala`) now also answers `isHead=true` in lingkup, where the
blob-only Path A previously said false. Queue routing is unchanged in
practice: `divisiUser()` can never return a kantor kode (override holds a
shift kode or `nonshift`; Tim words resolve office→`nonshift`), so no new
requester ever matches a kantor head in `antreanKepala`/`assertHeadStep`;
the head's own `divisionMemberIds` still resolve to `[self]`. Punch-queue
visibility for such heads changes from 403 to self-only-200, consistent
with the Path B decision rights they already had.

## Step 3 — scope matrix spot-check + full gate

Per-area suites run serially (one suite at a time, shared MariaDB):
`E2KelolaKaryawanTest` exit 0 (14 warnings / 70 assertions),
`FProfilKontakTest` exit 0 (22 / 149), `B1ScopeTest` exit 0 (4 / 18) after
the fix, `KoreksiAbsenTest` exit 0 (11 / 74), `UbahShiftTest` exit 0
(21 / 150), `B2RequestTest` exit 0 (10 / 64). Full folder
`php artisan test tests/Feature/Hris` exit 0: 0 failures, 2505
assertions. All warnings are the pre-existing missing-`/app/.env`
bootstrap notice (traced to `LoadEnvironmentVariables::safeLoad`; exit
code unaffected) — this worktree has no `.env` per instructions and none
was created. `php -l` clean on all five files; `Pint --test` PASS
(5 files).

## Commit

`90cea07` on `advisor/012-head-resolver`, style `refactor(hris): …` with
`Tests:` line, 5 files / +98 −50. Not pushed, no PR, `plans/README.md`
untouched per reviewer instruction. Worktree clean.
