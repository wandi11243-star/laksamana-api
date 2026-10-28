# Plan 028: Linux-native docs (CLAUDE paths, worktree bootstrap)

> **Executor instructions**: Follow this plan step by step. Run every verification command and confirm the expected result before moving on. Touch only the files listed as in scope. If any STOP condition occurs, stop and report — do not improvise. When done, update the status row for this plan in `plans/README.md` — unless a reviewer dispatched you and told you they maintain the index.
>
> **Drift check (run first)**: `git diff --stat 029c5a6..HEAD -- CLAUDE.md tools/agent-worktree.mjs docs/agents/worktrees.md`
> On mismatch, compare excerpts below against live code; treat contradiction as STOP.

## Status

- **Priority**: P3 | **Effort**: S | **Risk**: LOW | **Depends on**: none
- **Category**: docs | **Planned at**: commit `029c5a6`, 2026-10-28

## Why this matters

Every Linux agent starts by prepending a nonexistent Windows PHP path then debugs a phantom "wrong PHP" failure; every Linux worktree bootstrap pastes PowerShell the shell rejects. Docs-only, zero behavior risk, unblocks all future agent work on Linux.

## Current state

- `CLAUDE.md:27-28` (Laragon/MySQL + Herd php paths), `:127` (`export PATH="/c/..."` prepend).
- `tools/agent-worktree.mjs:283-286` (PowerShell-only bootstrap); `docs/agents/worktrees.md:125` (`tasklist | grep -c php`).
- Proven working Linux equivalents from this batch: `docker exec -e DB_HOST=... lm-php` with host-network MariaDB (record the exact env set), `pgrep -c php`.

## Commands you will need

| Purpose | Command | Expected on success |
|---|---|---|
| Verify snippets | Run each documented Linux command verbatim in a shell | exit 0 (record outputs) |
| Lint | n/a | — |

## Scope

**In scope**: `CLAUDE.md` (guard both Windows blocks with per-OS lines — keep Windows lines, add Linux equivalents; do not delete), `tools/agent-worktree.mjs` (print both PowerShell and `export` variants), `docs/agents/worktrees.md` (`pgrep` line + Linux note).

**Out of scope**: any code, CI, scripts' behavior (output text only).

## Git workflow

- Branch: `advisor/028-linux-docs`
- Commit style `docs(repo): ...`. Do NOT push or open a PR. Work only in the provided worktree.

## Steps

### Step 1: CLAUDE.md per-OS guards

Keep every Windows line; add the Linux equivalent beside it (system `php`/`mysql` from PATH, or the lm-php docker pattern with the exact env set if system PHP is absent).

**Verify**: each Linux snippet runs verbatim → record outputs.

### Step 2: Worktree script output

Print both variants; fix the process check to `pgrep -c php` with a Windows fallback note (keep `tasklist` for PowerShell).

**Verify**: run the script's bootstrap print path if invocable without side effects; else paste exact new output text in the report.

## Test plan

- Snippet runs are the verification (recorded outputs).

## Done criteria

- [ ] A fresh Linux agent can follow the docs without inventing paths; no Windows content removed; `plans/README.md` updated

## STOP conditions

- A snippet only works in this specific container setup (mark it as such explicitly instead of generalizing).
- Drift from excerpts.

## Maintenance notes

- Keep both OS paths maintained on every future setup-doc change; reviewers should check both variants.
