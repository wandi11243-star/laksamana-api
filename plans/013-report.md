STATUS: COMPLETE
STEPS:
- Step 1 (message-provenance matrix): done. Ran the focused suites with their
  existing bad inputs and read controller/service code. Findings, per
  duplicated check (controller `$r->validate()` fails first over HTTP with a
  framework-English 422 `{message,errors}` envelope; service `HrisError`
  fails with Indonesian `{error:{code,message}}`):
  - `jenis`/`status`/`arah`/`jam`/`tanggal_kerja`/`alasan`/`nota`/`catatan`/
    `idempotency_key`/`lampiran*` shape rules (`required`/`string`/`integer`/
    `date_format`/`max`/`nullable`/`sometimes`) — client sees the controller
    only for malformed-shape input; all existing tests that assert a
    code/message pin the SERVICE Indonesian error (saldo_kurang, IZIN proof,
    version_conflict, already_decided, 'Penolakan wajib disertai catatan
    untuk kru.', tanpa_jadwal, tanggal_lewat, shift_mulai, sudah_ada_ketukan,
    tanggal_masa_depan, terlalu_lama, sel_berubah, sudah_menunggu, 409s).
    Shape-failure tests assert status 422 ONLY (e.g. arah 'ISTIRAHAT' 9 chars
    > max:8 in KoreksiAbsenTest:142-145; jam '25:70' in :146-149; blok 3 in
    :115-118; DITOLAK-without-note in UbahShiftTest:369 and
    KoreksiAbsenTest:197-199) — no test pins any controller English message.
  - VALUE rules found in controllers (the only non-shape rules in scope):
    `min:1` on `berubah`/`version` (HrisRequestController destroy+decide) and
    on `blok` (HrisTimController storeKoreksi). Services already own these
    rejections (HrisRequestService cancelLocked/decideLocked version-match
    → 409 version_conflict; HrisKoreksiAbsenService filter_var blok>=1 →
    422 Indonesian). Grep over tests/ confirms NO test sends berubah=0,
    negative versions, or blok=0 to these endpoints. Safe subset = these 5
    `min:1` spots; everything else stays (already shape-only).
  - No STOP triggered: no client (test) depends on controller English text.
    Observation (not a STOP): there is no `lang/` or `resources/lang/`
    directory and `config/app.php` locale defaults to `en`, so controller
    validation failures render framework-English — reported, not
    standardized, per plan.
- Step 2 (move semantics to services): done — realized as deleting the
  controller-side value duplicates; services already owned every semantic
  check, so no service edit was needed (and stacked decide/cancel/version/
  lock logic from plans 001/002 untouched). Controllers now allow only
  presence/type/format/length; services are the sole emitters of value
  rejections. Verification: focused suites green UNMODIFIED — B2RequestTest
  14 passed/87 assertions, UbahShiftTest 21 passed/150 assertions,
  KoreksiAbsenTest 11 passed/74 assertions (identical counts to pre-change
  baseline; the only warnings are the expected `file_get_contents(/app/.env)`
  phpdotenv notices from running with no `.env`; zero failures), each file
  run serially in its own `docker run` invocation. `php -l` clean on both
  controllers; `php vendor/bin/pint --test` PASS 2 files. No test file
  touched, proving no contract drift.
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Http/V1/HrisRequestController.php (-4: dropped `min:1`
  from `berubah`/`version` in destroy + decide; now nullable integer)
- app/Modules/Hris/Http/V1/HrisTimController.php (-1: dropped `min:1` from
  `blok` in storeKoreksi; now sometimes integer)
- CONTRIBUTING.md (+17: 'Validation ownership' convention paragraph —
  shape in controllers, semantics + sole HrisError emission in services)
- Commit 9683c6b on branch advisor/013-validation-ownership (not pushed).
  plans/README.md left untouched per override.
NOTES:
- Judgment call on scope: in-scope controllers were already shape-only
  except the five `min:1` value rules, and in-scope services already owned
  every corresponding semantic check (including version-match 409s and the
  blok filter), so the "move" is controller-side deletion only — no service
  file changed, nothing weakened (berubah=0/negative now reaches the service
  version-match → 409 instead of controller 422; blok=0 reaches the service
  filter → Indonesian 422; both still rejected, owner moved to service).
- Out-of-scope pagination bounds (`min:1`/`max:*` on page/per_page in index
  actions) and roster date rules left as-is per scope.
- Drift check: `git diff 029c5a6..HEAD` on the three files shows only the
  expected stacked-plan shifts (version/plock guards in decide/cancel +
  this plan's min:1 removals); no contradiction with plan excerpts.
