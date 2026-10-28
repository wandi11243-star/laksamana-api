STATUS: COMPLETE
STEPS:
- Step 1 (contention outcome): done — added single-winner test (second spender on
  exhausted CUTI gets saldo_kurang/422, no loser rows, saldo unchanged). Literal
  cross-connection interleaving is not expressible in this harness (see NOTES);
  pinned the guaranteed outcome class sequentially instead, per the plan's own
  Test-plan fallback ("assert the invariant (single winner) instead").
  Verification: `php artisan test tests/Feature/Hris/B2BalanceTest.php` green 3x
  consecutively — `Tests: 12 warnings (66 assertions)`, 0 failures each run
  (warnings are pre-existing `file_get_contents(/app/.env)` noise on all 12
  tests: worktree has no .env by design, config passed via docker env).
- Step 2 (replay pins): done — kembalikan twice returns identical rows with a
  single PENGEMBALIAN set and saldo restored once; earn twice returns the single
  earn row with saldo counted once. Verification: same 3 green runs as above.
- Lint: done — `php -l tests/Feature/Hris/B2BalanceTest.php` clean;
  `php vendor/bin/pint --test tests/Feature/Hris/B2BalanceTest.php` PASS (1 file).
- Commit: done — f14ae97 on advisor/018-ledger-races, style `test(hris): ...`
  with `Tests:` line. Not pushed (per instructions).
FILES CHANGED:
- tests/Feature/Hris/B2BalanceTest.php (+59: 2 imports, 3 new tests, inline comment)
NOTES:
- Drift reconciled, production untouched: the plan excerpt cites GET_LOCK, but
  the live code (incl. stacked 008/ccbbccd + 14-day 478eb64 changes) uses
  lockForUpdate row locks (`HrisBalanceService::lockLedger`, called at the top
  of the gunakan()/kembalikan() transactions) — no GET_LOCK anywhere. Test
  comments document the row-lock guarantee, not named locks.
- Why no literal two-connection test: Tests\TestCase wraps every test in a
  transaction on every connection, so an independent handle never sees the
  uncommitted fixture rows; the ledger (unlike UbahShift's $ujiSebelumCAS /
  $ujiSesudahTulis / $ujiGagalTulis seams) exposes no mid-transaction hook to
  hold a lock open deterministically. A cross-connection attempt would either
  block on lock-wait (QueryException, not the app's saldo_kurang outcome) or
  pass vacuously (loser sees empty committed state) — both unfaithful, so per
  the STOP rule against faking it, the tests pin outcome classes with real
  service calls + real DB, no mocks, no seams added.
- No STOP condition triggered: no test exposed a race (all green, incl. 9
  pre-existing tests), no unrelated-test failure occurred (no re-run needed),
  plans/README.md left untouched per dispatcher override.
