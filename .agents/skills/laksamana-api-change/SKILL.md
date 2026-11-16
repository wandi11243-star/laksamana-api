---
name: laksamana-api-change
description: Use when implementing a backend fix or feature, changing an API contract, or modifying database behavior in laksamana-api. Trace callers, preserve module contracts, and select the relevant local checks.
---

# Change the Laksamana API

## Trace the affected behavior

Start at the module route (or the command or job that triggers the behavior). Follow it through the controller to the service, then find the service's other callers. A legacy action and a v1 route can share a write path while returning different responses. Use the module's route files to establish which surfaces exist. When caller expectations are unclear, inspect the consuming Office or HRIS client. The sibling legacy Office checkout is a read-only specification. If a sibling checkout is absent (for example in CI or a cloud agent), say which caller or legacy reference could not be read and report that compatibility check as pending.

For core schema or ERP v2 changes, check team ownership in §6 of the [repo working notes](../../../CLAUDE.md), the relevant [area design](../../../docs/erp/), and [architecture decisions](../../../docs/adr/). Migrations target the core connection. Use local databases for development and verification.

## Preserve the caller's contract

Read the module's [API contract](../../../docs/api/), the nearest comparable implementation, and its feature tests. Identify what happens to an existing caller that omits a new parameter. Where applicable, preserve response shape, authorization, concurrency checks, and domain error codes and messages unless the requested behavior changes them.

Validate request shape in the controller. Put business rules and their Indonesian domain errors in the service so every caller gets the same decision. See the [validation conventions](../../../CONTRIBUTING.md).

Update the module contract when public behavior changes. Check the scoped prefixes in the [OpenAPI drift checker](../../../tools/openapi-check.php). For covered endpoints, reflect contract changes in the [OpenAPI document](../../../docs/api/openapi.json) and run `php tools/openapi-check.php` for route or method changes.

## Verify the change

Cover the requested behavior in the affected module's tests, including an existing caller when compatibility matters. From the repo root, run `php artisan test tests/Feature/<Name>` once for the touched module, using the restored local test data described in the [contributor guide](../../../CONTRIBUTING.md). For a cutover, follow the connection-specific pass criteria in §4 of the [repo working notes](../../../CLAUDE.md).

If a legacy wire response changes, consider the optional module check `node tools/parity/parity.mjs <module>` against local clones. Report the actual Pest `Tests:` line. If local data is unavailable, identify the pending feature test command and report the results of any checks that did run. CI runs the unit suite and skips the database-backed feature suite.
