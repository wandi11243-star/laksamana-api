# Laksamana API — working notes for Claude

One Laravel 12 backend replacing the 16 small PHP backends of `../laksamana-office`
(`<modul>-mysql/api.php` + `lib_*.php`). It reuses the EXISTING MySQL databases
(cPanel/Rumahweb, MariaDB 10.11) and serves two surfaces:

1. **`/api/v1/...`** — clean REST for new apps. Sanctum Bearer tokens, one envelope.
2. **Legacy compat** — the old URLs (`/<modul>-api-mysql/api.php`, `/stock-api-mysql/<file>.php`,
   `/absensi/api/api.php`, `/ticketing-api/api.php`) with byte-compatible behaviour, so the
   existing `deploy/*` frontends switch by changing only their API base URL.

Working language for code comments: English. The legacy code is Indonesian; keep Indonesian
error strings/codes EXACTLY where frontends depend on them.

---

## 0. ABSOLUTE RULE — never touch live data

Same rule as laksamana-office CLAUDE.md §0. Claude never deletes, overwrites, migrates or
runs DDL against the production or dev servers. All work runs against **local copies**:

```bash
tools/restore-dumps.sh            # ../db-backup/*.sql.gz -> local MySQL (127.0.0.1), prod naming
tools/restore-dumps.sh prod stock # just one module
```

Local MySQL: Laragon 8.4 (`C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqld --datadir=C:/laragon/data/mysql-8.4`),
root without password. PHP: `C:\Users\dwip\.config\herd-lite\bin\php.exe` (8.4) — prepend it to PATH.
Linux (this machine only — container names are local, not general): no system `php`/`mysql`
on PATH (`which php mysql` → both "not found", exit 2), so there is no PATH to prepend.
Use the machine-local Docker PHP instead; prefix every `php ...` command in §4 with:
`docker exec -e DB_HOST=127.0.0.1 -e DB_PORT=3307 -e DB_PASSWORD=root -e DB_LEGACY_PASSWORD=root lm-php`
(verified: `... lm-php php --version` → PHP 8.4.26; `... lm-php php artisan --version` →
Laravel Framework 12.69.2) against host-network MariaDB `lm-local-maria` on 127.0.0.1:3307.
If `lm-php` is stopped, run `docker start lm-php` first.
On another Linux machine (the second developer), use system `php`/`mysql` from PATH when present.

Writing CODE that deletes is fine; executing deletes happens only on local copies.
Laravel migrations run ONLY on the `core` connection. Never create a migration for a legacy table.

`../laksamana-office` is READ-ONLY for this project: it is the old app, still in use and
maintained by other developers. Read it as the spec; never edit, commit, branch or open PRs
there. If a fix would need a change on that side, say so in the issue and stop.

**No AI attribution.** Never add `Co-Authored-By: Claude …` (or any AI co-author trailer) to a commit, and never write "Generated with Claude Code", 🤖, or any other mention of Claude/AI in PR, issue or review text. Commits and PRs appear as the developer's own work.

---

## 1. Layout

```
app/Support/            shared kernel
  Modules.php           registry: Modules::db('stock'), ::connectionName, ::databaseName, ::dataDir
  JsonDoc.php           the `data` LONGTEXT JSON — decode keeping {} as OBJECT (never assoc) + Eloquent cast
  NamedLock.php         GET_LOCK('<dbname>:<name>') — same lock names as legacy, so old & new serialise together
  Legacy/               LegacyController (base), LegacyRequest (text/plain JSON body), Envelope,
                        Sesi (port of lib_sesi.php), LegacyCors
  Api/ApiResponse.php   v1 envelope: {data, meta} / {error:{code,message,details}}
app/Auth/               AccountUser (legacy users table), OfficeAccess (module truth table),
                        LegacySessions (old 64-hex tokens), CorePersonalAccessToken, Middleware/RequireModule
app/Modules/<Name>/
  Services/             ALL business rules. Legacy and v1 controllers both call these.
  Models/               (optional) Eloquent models; connection via Modules::connectionName('<key>')
  Http/Legacy/          <Name>LegacyController extends App\Support\Legacy\LegacyController
  Http/V1/              REST controllers
  routes/legacy.php     old URL(s)    — auto-loaded, `legacy` middleware group
  routes/v1.php         /api/v1/...   — auto-loaded, `api` middleware group
config/laksamana.php    module registry (connection, db name, data_dir, legacy path)
tests/Feature/<Name>/   Pest tests
tools/parity/           old PHP vs Laravel diff runner + cases/<module>.json
```

Module keys (config/laksamana.php is the source of truth): account absensi akademi bd dw event
ticketing finance hlife hr jadwal kompas konten marketing menu news homepage hris infopagi
reservasi stock automation radar. event+ticketing share `lakk5493_db_ems`. `menu`, `news`,
`homepage`, `hris`, `infopagi` and `automation` are greenfield (no legacy); `radar` only reads
other modules. `menu`, `news` and `homepage` live in `core`
(docs/modules/menu.md, docs/modules/news.md, docs/modules/homepage.md).

## 2. Porting checklist (per module)

1. Read the legacy `api.php` + `lib_*.php` COMPLETELY (they are the spec; comments explain
   incidents — keep those rules). Read the live schema from the restored local DB
   (`SHOW CREATE TABLE`), NOT the repo `schema.sql` (it is stale for many modules).
2. `Services/*` — port every action. Keep behaviour identical: validation order, error
   codes/messages, what is written, locks, transactions, append-only / no-DELETE rules,
   optimistic concurrency (baseTs, _ver, baseUpdatedAt/_sejak/sidik, _rev…).
   Use `Modules::db('<key>')` + parameterised SQL (EMULATE_PREPARES=false — each `?`/name once).
   Do NOT port runtime DDL (`*_pastikan`, ALTER): tables already exist live. If code must
   tolerate a missing optional column, check `information_schema` read-only and degrade.
   **Exception — legacy bugs the owner decided to fix:** when an issue carries an
   "Owner decision (…): fix it" comment, fix that behaviour instead of reproducing it.
   Remove the parity case that pinned the old behaviour, pin the new one with a Pest test,
   and note the change in `docs/modules/<module>.md`. Everything else stays identical.
3. `Http/Legacy/<Name>LegacyController` — `match ($req->action)` → service → exact legacy
   envelope (Envelope::okData / error / flat / statusError / raw streams). Keep open
   endpoints open (ping, stats, cross-module reads like shiftHari, headIds, jadwalDW, eventsHari,
   dpMasuk, designReqs, listDivisiRoster, listModuleRoster, probeTulis).
   Session-gated actions: `app(Sesi::class)->user($req)` / `requireModule(...)` and the
   `Sesi::reject*()` helpers (exact `sesi_tidak_sah:` / `tanpa_modul:` / `tidak_berhak:` messages).
   The acting user's NAME always comes from the session, never from the request body.
4. Cross-module HTTP calls in legacy code become direct service calls
   (e.g. headIds → App\Modules\Jadwal\Services\HeadDirectory, whoami → OfficeAccess).
5. `Http/V1` — granular REST (no whole-state saveAll). `auth:sanctum` + `module:<key>` /
   `module:<key>,admin` middleware. Responses via ApiResponse. Expose concurrency explicitly
   (ETag/If-Match or a `version` field) using the module's existing version column.
   **v1 must be FEATURE-COMPLETE per module.** It is the long-term contract for the old
   laksamana-office (which may migrate onto it), the future **laksamana-office-vue** (Vue + Nuxt UI,
   same DBs and same menus), and any other app. Derive the feature list from the module's
   frontend menus (`NAV_DEF`/`TITLES` in `deploy/<m>/index.html`) and document the contract in
   `docs/api/<module>.md`.
6. `tests/Feature/<Name>/` — Pest. The base TestCase wraps EVERY connection in a transaction,
   so tests may write. Use real rows from the restored DB. One HTTP request per auth identity
   per test (guards cache the user within a test).
7. `tools/parity/cases/<module>.json` — reads for every action + the important write paths.
   `node tools/parity/parity.mjs <module>` should print `N/N identical` (optional, see §4 pass criteria). Ignore only
   volatile fields (ts, backend, generated ids/tokens) — never ignore real behaviour.
8. **Milestone.** Finishing a module = commit + annotated tag (`git tag -a m<N>-<name>`) + a row in
   `docs/MILESTONES.md` + status tables in `docs/modules/README.md` and §5 below.

## 2a. Servers cache config and routes (api#312)

Production and dev run `php artisan config:cache && php artisan route:cache`. Both must
be rebuilt after every deploy and `.env` change (`tools/deploy-ssh.sh` does it; an FTP deploy
deletes the caches, so the app runs uncached until someone rebuilds them). Under a cached
config `env()` returns null outside `config/`: **never call `env()` in app code**. Read
`config('…')` and put the `env()` call in `config/*.php`. `tests/Unit/NoEnvOutsideConfigTest.php`
enforces this in CI. Details: `docs/deploy.md` "Route and config cache".

## 3. Files on disk

Legacy data dirs (`/home/lakk5493/<x>-db`) are configured per module via `<KEY>_DATA_DIR`
env and `Modules::dataDir('<key>')`. Keep key formats (`rc_<hex>.<ext>`, `ev_…`, `@f:<key>`,
`lp_…`) and folder layout identical — old and new backends share these folders during cutover.

## 4. Commands

```bash
# Windows (Git Bash) only — prepend Herd PHP:
export PATH="/c/Users/dwip/.config/herd-lite/bin:$PATH"
# Linux: no prepend — system php from PATH when present, else the §0 docker prefix.
php artisan test                         # Pest
php artisan test --filter=Stock
node tools/parity/parity.mjs account     # old vs new, local DB clones (never live)
node tools/devproxy/serve.mjs            # old deploy/* frontends on :8080, account+marketing -> Laravel, rest legacy PHP
node tools/e2e/marketing.mjs             # headless walkthrough of deploy/marketing against Laravel (local DB)
php artisan route:list --path=api/v1
```

CI (`.github/workflows/ci.yml`) runs on every push and PR: `php -l`, Pint `--test`,
`tools/anonymise.mjs --self-check`, the DB-free Unit suite (`php artisan test --testsuite=Unit`),
`route:list`, `tools/openapi-check.php`, and a second `migrate` job (core migrate → rollback 1
→ migrate on MariaDB 10.11).
Feature tests need the restored dumps (§0), so CI skips them explicitly until
the anonymised set from #9 can be restored in CI.

### Pass criteria — keep them LOW (owner's call, 2026-09-26, tightened 2026-09-27)

Speed beats exhaustive local verification. The bar to merge a PR is:
**CI green** (lint, Pint, Unit, routes) **plus the touched module's tests green locally**.
Nothing else is required.

- **Required:** before opening a PR, run the touched module's folder once
  (`php artisan test tests/Feature/<Name>`) and report the `Tests:` line in the PR.
  For a cutover, run it on legacy AND with `DB_<NAME>_CONNECTION=core`, plus
  `tests/Feature/Core/<Name>*`. CI runs no feature tests, so this is the only check
  that the module still works. Seconds, not minutes.
- **Never** run the full suite, never run it once per connection, never chunk it,
  never re-run it after a rebase. Never run two suites at once.
- Parity (`parity.mjs`) is optional; run it for the one module you changed, only if
  you changed a legacy wire shape.
- "Pest is green" in an issue means the module's own tests, not the full suite.
- A slow test run is a bug in the harness to report, not a reason to split the run.

The test harness (`tests/TestCase.php`) skips `migrate:fresh` when the migration files
are unchanged (stamp in `test_schema_stamp`) and runs `core:import` once per process,
so a module folder takes seconds after the first run.

### Worktrees — one per issue, verified

```bash
node tools/agent-worktree.mjs <issue> <slug>    # -> ../wt-<issue>-<slug>, from origin/main
node tools/agent-worktree.mjs --check <path>    # re-verify an existing worktree
```

Never symlink or junction a whole `vendor/` into a worktree. Composer bakes
`$baseDir = dirname($vendorDir)` into `vendor/composer/autoload_*.php`, so a linked
vendor makes PHP load **this** checkout's `app/**` and `tests/**`: `php -l` passes
and your edits look ignored by `artisan`, Pest and `tools/parity`, with no warning
(`core:import --list` not showing your importer is the tell). The script copies
`vendor/autoload.php` + `vendor/composer/` for real, links only the package
directories, and proves with a PHP reflection probe that `App\…` resolves inside
the new worktree. Worktree names come from the **issue**, never an agent label, so
two agents cannot end up sharing a checkout. Details: `docs/agents/worktrees.md`.

## 5. Status

| module | legacy compat | v1 | parity |
|---|---|---|---|
| account | done | auth + admin | 139/139 |
| jadwal | done | cells, shifts, requests, settings, heads | 35/35 |
| marketing | done | full contract (docs/api/marketing.md) | 46/46 · frontend e2e 25/25 |
| dw | done | full contract (docs/api/dw.md) | 110/110 · frontend e2e 25/25 |
| konten | done | full contract (docs/api/konten.md) | 22/22 · frontend e2e 23/23 |
| absensi | done | full contract (docs/api/absensi.md) | 38/38 · frontend e2e 30/30 |
| akademi | done | full contract (docs/api/akademi.md) | 25/25 · frontend e2e 31/31 |
| hlife | done | full contract (docs/api/hlife.md) | 22/22 · frontend e2e 28/28 |
| bd | done | full contract (docs/api/bd.md) | 32/32 · frontend e2e 34/34 |
| event | done | full contract (docs/api/event.md) | 65/65 · frontend e2e 24/24 |
| hr | done | full contract (docs/api/hr.md) | 21/21 · frontend e2e 47/47 |
| finance | done | full contract (docs/api/finance.md) | 92/92 · frontend e2e 35/35 |
| kompas | done | full contract (docs/api/kompas.md) | 102/102 · frontend e2e 53/53 |
| reservasi | done | full contract (docs/api/reservasi.md) | 30/30 · frontend e2e 31/31 |
| stock | done (19/19 files) | full contract (docs/api/stock.md) | 214/214 · frontend e2e 17/17 + 25/25 + 25/25 |
| ticketing | done | full contract (docs/api/ticketing.md: public shop, Buyer sessions) | 83/83 · frontend e2e 15/15 |
| menu | n/a (greenfield) | full contract (docs/api/menu.md) | n/a — no legacy |
| news | n/a (greenfield) | full contract (docs/api/news.md) | n/a — no legacy |
| homepage | n/a (greenfield) | event & promo slider, public + office (docs/api/homepage.md) | n/a — no legacy |
| hris | n/a (greenfield) | B1–B6 backend (docs/api/hris.md); clients in laksamana-hris, mobile face + punch not working yet | n/a — no legacy · Pest 121 passed, 1 skipped |
| radar | n/a (no backend; reads 4 modules) | read-only board (docs/api/radar.md) | n/a — no legacy backend |

## 6. Two teams (since 2026-10-02)

Two teams work in this repo, each with its own Claude. Neither remembers the other’s
conversations: anything the other team needs must be written in the repo.

| | Team A — migration | Team B — platform / ERP |
|---|---|---|
| Goal | retire the old Office safely (laksamana-office-vue on v1) | the ERP: one relational `core`, `/api/v2` |
| Owns | `app/Modules/*`, `routes` v1/legacy, `docs/api/<module>.md`, `docs/modules`, `tools/parity`, `tests/Feature/<Module>` | `app/Core`, `app/Erp` (v2), `database/migrations` (core; a Team A greenfield module asks Team B to review its migration), `docs/adr`, `CONTEXT.md`, `docs/db`, `docs/erp`, `docs/api/v2` |
| Issue label | `tim-a` | `tim-b` |

- **Core is being redesigned (ADR-0006).** The per-Backend `core` tables (`<modul>_*`) are
  frozen: no new tables, columns, importers or cutovers. Identity and `menu`/`news`/`homepage`
  are kept. New tables are v2 tables designed per area in `docs/erp/` and follow ADR-0007.
- Team A does not change the `core` schema. Team B does not change a v1 field without Team A’s
  approval; v2 endpoints are announced in `docs/api/v2/<area>.md` before they are built.
- Open business questions and the owner’s answers: `docs/erp/pertanyaan-owner.md`.

## Agent skills

For backend fixes, features, API contract changes, or database changes in this repo, read and apply the [shared change skill](.agents/skills/laksamana-api-change/SKILL.md) before editing.

### Issue tracker

Issues live in GitHub Issues for `dwipapap/laksamana-api` (`gh` CLI). See `docs/agents/issue-tracker.md`.

### Triage labels

Default five labels: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: `CONTEXT.md` + `docs/adr/` at the repo root (created lazily by `/domain-modeling`). See `docs/agents/domain.md`.
