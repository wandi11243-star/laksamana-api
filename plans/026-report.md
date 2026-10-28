# Plan 026 report — Laravel 13 upgrade

STATUS: COMPLETE (with qualifications — see NOTES; no STOP condition fired)

## STEPS

- Step 0 (preconditions) — done with one deviation. Branch `advisor/026-laravel-13`
  stacked on `c8042af` (+025 commits). `composer show laravel/framework` first
  reported **v12.69.2** while `composer.lock` pinned **v12.70.2** (the copied-in
  vendor/ was stale). Ran `composer install`, re-verified: `* v12.70.2`,
  `released: 2026-10-27`. Git tree + lockfile were the correct v12.70.x base, so
  proceeded instead of STOPping (judgment call, documented). PHP container:
  `PHP 8.4.26 (cli)` via `lm-php-api:verify php -v`. `git status` clean before
  starting.
- Step 1 (v13 checklist mapping) — done. Read
  `https://laravel.com/docs/13.x/upgrade` in full; mapped every item against the
  repo with grep. Applicable: dependency bumps only (framework ^13, tinker ^3;
  pest already ^4.7, phpunit not a direct dep, boost not installed). Everything
  else N/A with evidence: no `VerifyCsrfToken`/`withoutMiddleware` refs; no
  query-builder `upsert(` (only `updateOrCreate` + private `firstOrNew` helpers);
  all cached payloads are arrays/scalars (no objects → `serializable_classes`
  safe); cache/redis/session prefixes already explicit AND already hyphenated
  v13-style (`config/cache.php:115`, `config/database.php:221`,
  `config/session.php:130`); no domain routes, queue listeners, `extend(`,
  delete-join, pagination view refs, morph pivots, `Container::call`,
  `Str::*Using` factories, `Js::from`, custom Store/Queue/Dispatcher/
  ResponseFactory/MustVerifyEmail impls, password resets, HTTP `throw`
  overrides, model instantiation in `boot()`, global `array_first` helpers,
  `withScheduling`. No config sync performed (out of scope).
- Step 2 (bump + fallout) — done. `composer.json`: `php ^8.2→^8.3`,
  `laravel/framework ^12.0→^13.0`, `laravel/tinker ^2.10.1→^3.0`.
  `composer update laravel/framework --with-dependencies` failed (tinker locked
  at 2.11.1 by partial update) → reran as
  `composer update laravel/framework laravel/tinker --with-dependencies` →
  success: framework **v12.70.2 → v13.39.0**, tinker **2.11.1 → 3.0.2**,
  symfony 7.4 → 8.1, guzzle 7 → 8, brick/math, guzzlehttp libs. Sanctum ^4.0
  resolved fine — no dependency BLOCKED, no STOP. Zero checklist-demanded code
  changes (no fallout fixes needed).
  - Churn (`git log --oneline -30 --stat`): Hris 57, Kompas 3,
    Marketing/Jadwal/Dw 1 each → ran Unit + Hris + Kompas. DB for Feature
    suites: `-e DB_PORT=3307 -e DB_PASSWORD=root` (local `lm-local-maria`,
    host 127.0.0.1:3307, holds restored DBs incl. `lakk5493_laksamana_core_test`).
  - Unit: `php artisan test tests/Unit` → **46 passed (277 assertions), exit 0**.
  - Hris (`tests/Feature/Hris`): run2 **7 failed** (incl. DeadlockExceptions in
    `B3MealTest`/`B2BalanceTest`), run3 **0 failed / 335 warnings (2505
    assertions)**, run4 (final vendor) **0 failed / 335 warnings (2505
    assertions)**. The 335 warnings are all one environmental notice:
    `Test Triggered PHP Warning … File/Reader.php:73 —
    file_get_contents(/app/.env): No such file` (worktree has no `.env` by
    harness design; tests still pass, single-warning file exits 0). The run2
    failures never reproduced (two consecutive clean full runs, no code
    changed between runs) → transient, see NOTES.
  - Kompas (`tests/Feature/Kompas`): **3 failed / 41 warnings (249 assertions),
    exit 2** — `InvestorAnalyticsTest investorRingkas` (dividen total 0 vs
    5000000), `LaporanOmsetTest` ×2 (`streamedContent()` on non-streamed
    response; `assertHeader(..., Closure)`). Proven PRE-EXISTING: stashed the
    bump, `composer install` → v12.70.2 vendor, reran Kompas → **identical 3
    failures, 41 warnings, 249 assertions**; then `stash pop` + reinstall →
    verified `framework v13.39.0`, `tinker v3.0.2`. Two failures are
    version-independent test bugs (v12 `TestResponse::assertHeader`/
    `streamedContent` verified byte-identical to v13 via the 12.x source; the
    controller returns `response($bin, 200, …)`, never streamed, by
    construction). Out of scope to fix (plan: only checklist fallout).
  - Smoke: `php artisan --version` → `Laravel Framework 13.39.0`;
    `php artisan route:list` → 734 routes, no boot errors.
- Step 3 (parity gate) — SKIPPED per the plan's own trigger condition: no
  legacy-surface code changed (`git diff --stat` = composer.json + composer.lock
  only), so no module parity run was triggered. No parity diff exists to
  report. (Behavioral coverage that did run: full Hris suite green incl.
  legacy-compat HTTP tests, plus legacy-exact Unit tests
  `TicketingQrPdfTest`/`RowSyncTest` green.)

## STOPPED BECAUSE

N/A — no STOP condition fired (no blocked dependency, no parity break, no
drift from excerpts).

## FILES CHANGED

Committed as `14855fc` on `advisor/026-laravel-13` (NOT pushed, per plan):
- `composer.json` — `php: ^8.3`, `laravel/framework: ^13.0`,
  `laravel/tinker: ^3.0` (sanctum stays `^4.0`, v13-compatible as resolved)
- `composer.lock` — regenerated (framework 13.39.0, tinker 3.0.2, symfony 8.1,
  guzzle 8, phpunit 12.5.33 via pest, …)

`plans/README.md` untouched per executor override.

## NOTES

1. Step-0 deviation: initial `composer show` said v12.69.2 (stale vendor copy);
   lockfile + git proved the v12.70.2 base. Synced with `composer install` and
   proceeded. Reviewer re-checking Step 0 will now see v13.39.0 (expected —
   the upgrade landed).
2. Hris run2's 7 failures (deadlocks) look like transient contention on the
   shared local MariaDB box (used concurrently by other sessions/worktrees),
   possibly aggravated by run2 being the first DB-touching run (migrate:fresh
   + full imports in-process). Evidence: single-process, no app-code change
   between runs, two subsequent full runs fully green. Not framework fallout.
3. Kompas's 3 failures are pre-existing on v12.70.2 (evidence above) and
   unrelated to this upgrade. Suggest a follow-up issue: two are test bugs
   (Closure to `assertHeader`, `streamedContent()` vs plain `response()`),
   one is `investorRingkas` dividen math/state (`total` 0; `tgl`/`num` are
   pure-PHP so likely fixture/state, not framework).
4. The 335 Hris + 41 Kompas `.env` warnings are harness-environmental (no
   `.env` in worktree by design; `APP_KEY` passed via `-e`). They do not fail
   tests but are noise the reviewer should expect in every Feature run.
5. Parity was not run (trigger condition not met). If the reviewer wants a
   full `parity.mjs` sweep as extra assurance, note it needs `../laksamana-office`,
   a `MYSQL_BIN` reaching 127.0.0.1:3307, and PHP — not attempted (out of plan).
6. Done-criteria read: v13 running ✓; Unit green ✓; Hris green (0 failed;
   warnings environmental) ✓; Kompas red-but-pre-existing (not upgrade
   fallout, needs its own issue); parity N/A per trigger condition.
