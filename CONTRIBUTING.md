# Contributing to laksamana-api

## Test data: anonymised set (no production dumps on your machine)

Pest and parity need real-shaped databases, but the owner's dumps contain
PINs, phone numbers, names and HR data. Contributors work with an
anonymised set instead, generated from those dumps by the owner:

```bash
node tools/anonymise.mjs --src ../db-backup --out ../db-backup-anon
DUMP_DIR=../db-backup-anon tools/restore-dumps.sh      # local MySQL only, like the prod restore
```

Ask the owner for the generated `db-backup-anon` directory (shared
privately, never committed), restore it with the second command, then work
normally: `php artisan test`, `node tools/parity/parity.mjs <module>`.

Rules:

- The anonymised set is **never committed** — not the dumps, not restored
  copies, nothing derived from them. `tools/anonymise.mjs` refuses an
  output dir inside the repo.
- `tools/restore-dumps.sh` drops and recreates local databases. It refuses
  non-local hosts, and it must never point at production or dev (CLAUDE.md
  §0). After verifying against one set, re-restore the other before
  continuing, so the machine is left as found.
- The anonymiser preserves what tests and access rules branch on (ids and
  relations, name uniqueness, PIN length/charset, phone uniqueness and the
  `08…` shape, division/office/HRD Tim words) and fakes the rest. If you
  port a module whose code branches on a **new** word or column, extend
  `tools/anonymise.mjs` (the `SEMANTIC` set and the column rules) and
  regenerate — and keep that module's tests green on the new set.
- Free-text notes (`catatan`, `alasan`, brief text) are left as staff wrote
  them; treat the set as test data, not as publishable content.

## Validation ownership: shape in controllers, semantics in services

- Controllers validate transport shape only: presence (`required` /
  `nullable` / `sometimes`), type (`string` / `integer`), format
  (`date_format`), and length (`max`, sized to the column). No value rules
  (`min`, `in`, allowed-value lists) in controllers.
- Services own ALL semantic rules (allowed values, calendar-valid dates,
  required-when conditions, version/staleness checks) and are the sole
  emitters of domain errors (`HrisError`, Indonesian messages). Service
  truncation (`mb_substr`) is defensive, not validation: overlong input is
  rejected at the controller boundary, never silently shortened as a
  business decision.
- Rationale: the same field must not be validated twice with different
  messages (framework-English 422 at the controller vs Indonesian
  `HrisError` in the service, depending on which trips first), and every
  rule change should need exactly one edit.
