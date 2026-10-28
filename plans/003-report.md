STATUS: COMPLETE
STEPS:
- Step 1 (confirm chunk format): done. Builder lines quoted from live code: `HrisBalanceService.php:192` `'sumber_id' => $prefix.($n === 0 ? '' : '#'.$n),` (gunakan chunks `#n`) and `:268` `'sumber_id' => $prefix.($n === 0 ? '' : '#k'.$n),` (kembalikan refund rows `#kn`). First chunk is the bare prefix, later chunks are `#`-separated. No STOP.
- Step 2 (anchor matches): done. All three sites now `where(sumber_id = prefix)->orWhere(sumber_id LIKE prefix.'#%')` inside a grouped closure: `HrisBalanceService.php:169-173` (gunakan), `:244-247` (kembalikan usage lookup, delta<0 kept), `:256-259` (kembalikan PENGEMBALIAN check), `HrisRequestService.php:623-626` (syncCutiJadwalLama). Verification: `php -l` clean on both service files + test file; `pint --test` PASS (3 files); grep confirms no bare `prefix%`/`jid%` LIKE remains (other LIKEs in HrisMealService are date-prefix `bulan-%`, out of scope).
- Step 3 (collision test): done. New test `does not confuse source ids that share a prefix` in `tests/Feature/Hris/B2BalanceTest.php:122-145`: earn 12 CUTI, gunakan 2 under `X123` (saldo 10), `kembalikan(X12)` must be `[]` (saldo stays 10), `gunakan(X12)` must deduct (saldo 9, rows match `/^X12(#[0-9]+)?$/`), repeat `gunakan(X12)` is idempotent (same row ids, saldo stays 9). Verification: full focused file green — `Tests: 8 warnings (50 assertions)`, 0 failures; the 8 warnings are a pre-existing environmental `file_get_contents(/app/.env)` notice affecting all tests in the file equally (no .env in worktree, config via docker env), not caused by this change. Mutation check: with service files stashed (old code) the new test FAILS (false refund of X123 rows under prefix X12); with fix restored it passes.
STOPPED BECAUSE: n/a
FILES CHANGED:
- app/Modules/Hris/Services/HrisBalanceService.php (3 anchored idempotency lookups)
- app/Modules/Hris/Services/HrisRequestService.php (1 anchored JADWAL_LAMA lookup)
- tests/Feature/Hris/B2BalanceTest.php (new prefix-collision regression test)
NOTES:
- Committed as `ccbbccd` on branch `advisor/003-like-anchor` with `Tests:` line; not pushed, no PR, per plan. `plans/README.md` index intentionally untouched per dispatcher override.
- First chunk uses the bare prefix with no suffix; the anchored form (`= prefix OR LIKE prefix.'#%'`) covers both.
- No LIKE-escape handling added for `%`/`_` in prefixes (ids are ULID/numeric in practice); flagging in case the reviewer wants it as follow-up.
