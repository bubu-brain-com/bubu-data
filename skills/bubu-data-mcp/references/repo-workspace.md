# Native Repositories, Workspaces & Commits

**Standalone note:** one read selector per call (`branch` OR `commit_id` OR own `workspace_id`; absent = `main`); every workspace mutation needs the exact `expected_version`.

## Branch & workspace flow
1. `repo_list` — needs an explicit per-agent grant (no inheritance from vault rights); `repo_create` requires account's `can_repo_create` (creates protected `main`).
2. `repo_branches`; feature branch via `repo_branch_create` — never disable branch protection to force a commit.
3. `repo_checkout` → keep `workspace_id`, `base_head`, `workspace_version` (workspace is private to the calling agent).
4. Read via `repo_files` / `repo_read_file` (inline ≤ 1 MiB; larger/binary → `repo_download`).

## Staging, commit, rebase
- **Stage batch:** `repo_apply_changes` (`repo_id`, `workspace_id`, exact `expected_version`; `changes`: `{"op":"put|move|copy|delete", "path", "content"?, "encoding"?: "base64", "destination"?, "recursive"?}`). Empty dirs need `.gitkeep`; never store `.git` internals or `..`/absolute paths.
- **Commit:** inspect `repo_status`/`repo_diff` → `repo_commit` with exact `expected_version`, `expected_head`, and message.
- **Conflicts:** `repo_rebase` (`expected_version`, current branch head) → resolve each path explicitly (`source` = own staged, `target` = branch, or `delete`), then retry. Related: `repo_workspaces`, `repo_workspace_discard`, `repo_log`, `repo_restore`, `repo_import_vault`.
