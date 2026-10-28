STATUS: COMPLETE
STEPS:
- Drift check — done. `git diff --stat 029c5a6..HEAD -- CLAUDE.md tools/agent-worktree.mjs docs/agents/worktrees.md` in wt-028 returned empty (no drift); live excerpts matched the plan.
- Step 1 (CLAUDE.md per-OS guards) — done. Verbatim snippet runs:
  - `which php mysql` → both "not found", exit 2 (no system php/mysql on PATH on this machine).
  - `docker exec -e DB_HOST=127.0.0.1 -e DB_PORT=3307 -e DB_PASSWORD=root -e DB_LEGACY_PASSWORD=root lm-php php --version` → PHP 8.4.26, exit 0.
  - `docker exec -e DB_HOST=127.0.0.1 -e DB_PORT=3307 -e DB_PASSWORD=root -e DB_LEGACY_PASSWORD=root lm-php php artisan --version` → Laravel Framework 12.69.2, exit 0.
  - `export DB_DATABASE='lakk5493_laksamana_core_test_x'` → set, exit 0.
  Every Windows line kept; Linux equivalents added beside them, container names explicitly marked machine-local per STOP condition.
- Step 2 (worktree script output) — done. `node tools/agent-worktree.mjs --help` → prints usage (`usage: node tools/agent-worktree.mjs <issue-number> <slug> ...`), exit 0, no side effects. The bootstrap print path only runs after creating a worktree, so it was not invoked; exact new bootstrap text (from the edited template literal) is pasted below. `node --check tools/agent-worktree.mjs` → syntax OK. `pgrep -c php` → `0`, exit 1 (no PHP processes; exit 1 when idle — documented in the note).
- New bootstrap output text (exact, `${dir}` interpolates at runtime):
  ```
  worktree ${dir}
  branch   ${branch}

  Bootstrap, once per shell (Windows PowerShell):
    cd ${dir}
    $env:PATH = 'C:\Users\dwip\.config\herd-lite\bin;' + $env:PATH
    $env:DB_DATABASE      = 'lakk5493_laksamana_core_test_<your-suffix>'
    $env:PARITY_TAG       = '<your-tag>'
    $env:PARITY_PORT_BASE = '<your-port-base>'

  Bootstrap, once per shell (Linux bash):
    cd ${dir}
    export DB_DATABASE='lakk5493_laksamana_core_test_<your-suffix>'
    export PARITY_TAG='<your-tag>'
    export PARITY_PORT_BASE='<your-port-base>'
    # PHP: system php from PATH when present, else the docker pattern in CLAUDE.md §0.

  Ship: commit -> git fetch origin && git rebase origin/main -> push ->
  gh pr create -B main ... -> gh pr checks <pr> -> gh pr merge <pr> --merge --delete-branch

  Re-check at any time:  node tools/agent-worktree.mjs --check ${dir}
  Delete when done:      node tools/agent-worktree.mjs --clean ${dir}
  Rules and etiquette:   docs/agents/worktrees.md
  ```
STOPPED BECAUSE: n/a
FILES CHANGED:
- CLAUDE.md (§0 Linux docker-php paragraph; §4 per-OS guard comments around the Herd PATH prepend)
- tools/agent-worktree.mjs (added Linux bash bootstrap block; PowerShell block untouched)
- docs/agents/worktrees.md (etiquette line: kept `tasklist | grep -c php`, added `pgrep -c php` + idle-exit note)
NOTES:
- Committed as b7a4bed `docs(repo): linux-native paths and worktree bootstrap` on advisor/028-linux-docs; not pushed. plans/README.md untouched per override.
- No Windows content deleted: diff is 18 insertions, 1 deletion, and the single deletion is the reworded etiquette line that preserves the `tasklist` text.
- Observation (out of scope, no change made): `node tools/agent-worktree.mjs --check <dir>` fails on this machine with `spawnSync php ENOENT / Is php on PATH?` because the script resolves PHP via `PHP_BIN || 'php'` and knows nothing of the docker pattern. A Linux agent wanting `--check`/`verify` here must `export PHP_BIN=...` to a docker shim or have system php. Flagging for the reviewer in case a follow-up plan should address it.
- `lm-php-api:verify` image exists in this docker host (created ~11 min before my check, likely by a sibling agent in this batch); I did not rely on it — docs reference only `lm-php` + `lm-local-maria`, both verified running.
