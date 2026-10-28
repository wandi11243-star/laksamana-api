STATUS: COMPLETE
STEPS:
- Step 0 (preconditions): done — HrisRequestService::shape() contains diajukan_at (line 207); 23 app/Modules/*/routes/v1.php files; baseline openapi-check exit 0 with 207 routes.
- Step 1 (warn-first extension): done — prefixes extended with api/v1/menu + api/v1/news; check reported 38 missing route-methods (20 menu, 18 news), 0 extras. Drift list matches the Menu/News route files exactly.
- Step 2 (backfill + snapshot): done — all 38 paths verified against MenuController/MenuOfficeController/NewsController/NewsOfficeController (status codes, If-Match guards, filters, foto 400/404 all match docs/api/menu.md|news.md; no contradictions, no STOP). Added menu/news tags, HrisRequest/HrisBalanceSummary/HrisBalanceRow/HrisBalanceBatch/HrisBalanceMutation components, 28 paths, and typed allOf 200/201 data on the 9 request/balance endpoints. Added tests/Unit/HrisOpenApiTest.php (3 tests). Added machine-contract cross-links to docs/api/hris.md|menu.md|news.md.
- Verification results: openapi-check exit 0, "OK — 245 route(s) match"; full Unit suite 49 passed (290 assertions, incl. 3 new); php -l clean on both touched PHP files; pint --test PASS on both files.
STOPPED BECAUSE: n/a
FILES CHANGED:
- docs/api/openapi.json (160→188 paths, 24→29 schemas, info title/desc, menu/news tags, 9 hris response wirings)
- tools/openapi-check.php (prefixes + coverage comment listing follow-up modules)
- tests/Unit/HrisOpenApiTest.php (new)
- docs/api/hris.md, docs/api/menu.md, docs/api/news.md (machine-contract cross-links)
NOTES:
- Committed as 91c86fc docs(api) + 0c1d258 test(hris) on advisor/024-openapi-integrity; not pushed. plans/README.md untouched per instructions.
- 428 version_required is now documented on the guarded menu/news PATCH/DELETEs though no existing JSON entry used 428 before; verified against both office controllers' guard() match arms.
- HrisBalanceRow uses $ref-with-JSON-pointer into HrisBalanceSummary properties (valid JSON, keeps PH/CUTI defined once).
- Live shape() pin needed a minimal container + unconnected resolver in the Unit test (date casts require a grammar + Date facade); it is installed and removed inside the one test, no queries run. If reviewers prefer zero Eloquent in Unit, the fallback is a static required-list pin only.
- Follow-up (out of scope): 17 modules still outside openapi-check prefixes — absensi, akademi, automation, bd, dw, event, finance, hlife, homepage, hr, infopagi, kompas, konten, radar, reservasi, stock, ticketing. Backfill one module per change following this pattern.
