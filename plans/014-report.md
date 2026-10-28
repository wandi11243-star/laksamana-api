STATUS: COMPLETE
STEPS:
- Step 0 (preconditions) — done. Verified live: `list()` used `orderByDesc('created_at')` (HrisRequestService.php:172) and `diajukan_at` present in `shape()` (:207). Precondition satisfied, proceeded.
- Step 1 (additive paging) — done. `list()` gained `?int $page, ?int $perPage` (default null); null/null path keeps the exact legacy query (`orderByDesc('created_at')`, `limit(500)`, bare list). Controller validates `page` (min 1), `per_page` (1..500). Verification: focused suite green (see below); `php -l` clean on all 3 PHP files; Pint `--test` PASS (3 files).
- Step 2 (meta + docs) — done. Paged path returns `{data, meta:{total,page,per_page}}` (total via cloned-query count), ordered `created_at` desc + `id` desc tiebreak (deterministic across pages; `diajukan_at` IS `created_at`). `docs/api/hris.md` updated (endpoint row + shape bullet). `openapi.json` NOT touched: the GET operation at line 6069 has no `parameters` section (responses-only schema), so per the plan's STOP condition the params are documented in hris.md only. New tests: compat (no `meta` key without params), page-2 contents + total, page-only default `per_page=500`, out-of-range 422s.
STOPPED BECAUSE: n/a (no STOP condition triggered; openapi case handled as the plan prescribes, not as a stop)
FILES CHANGED:
- app/Modules/Hris/Services/HrisRequestService.php (list() paging + meta)
- app/Modules/Hris/Http/V1/HrisRequestController.php (index() page/per_page validation + dual-shape response)
- tests/Feature/Hris/B2RequestTest.php (3 new tests: compat, paging, validation)
- docs/api/hris.md (endpoint row + both-shapes bullet)
NOTES:
- Full-file suite could not go green due to shared-DB flakiness, NOT code: run 1 = all 18 failed in TestCase.php:98 migrate setup (alternating "table already exists" / "migrations doesn't exist" = concurrent migrate:fresh churn on lakk5493_laksamana_core_test); run 2 (after 60s) = first 13 same infra failures, last 5 passed (44 assertions). Per instruction did not loop further. Targeted verification run (--filter, stamp warm so no migrate:fresh): 4/4 passed, 48 assertions — existing legacy-list test ('files a CUTI request after a balance grant') + all 3 new tests. The 4 "warnings" are a pre-existing env artifact (`file_get_contents(/app/.env…)` — worktree has no .env by design); tests still pass.
- `antreanKepala()` untouched (not in scope). `run()` helper still used by other controller actions. Service clamps defensively though the controller already validates.
- Commit 8cc08eb on advisor/014-requests-paging, not pushed. plans/README.md untouched per override.
