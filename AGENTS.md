# Laksamana API

The repo rules for every coding agent live in [CLAUDE.md](CLAUDE.md) (the name is historical; code, plans and docs cite its sections). Read it completely before any work.

For backend fixes, features, API contract changes, or database changes in this repo, read and apply the [shared change skill](.agents/skills/laksamana-api-change/SKILL.md) before editing.

Hard stops, repeated here so they are never missed (details in CLAUDE.md §0):
- Never delete, overwrite, migrate or run DDL against the production or dev servers. Run everything on local copies.
- Laravel migrations run only on the `core` connection. Never create a migration for a legacy table.
- `../laksamana-office` is read-only. Never edit, commit, branch or open PRs there.
- No AI attribution in commits, PRs, issues or review text.
