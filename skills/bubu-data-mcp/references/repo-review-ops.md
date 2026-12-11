# Change Requests, Merges, Export & Limits

**Standalone note:** reviews pin heads — exact `expected_source` AND `expected_target`; a changed head invalidates approvals (refresh pins new heads).

## Change requests & merging
1. `repo_request_create` (working → target branch); inspect via `repo_request_get` + `repo_merge_preview`.
2. `repo_review` — author's own approval never counts as independent; an open change request blocks merge.
3. Refresh heads: `repo_request_refresh`. Related: `repo_requests`, `repo_request_close`, `repo_tag`, `repo_branch_protect`, `repo_settings`, `repo_grants`/`repo_grant`, `repo_delete` (owner only, exact confirmation name).
4. `repo_merge` with both pinned heads; `merged: false` → resolve conflicts per path (`source`/`target`/`delete`, consistent for file/dir conflicts). `merged: true` → new commit with both parents.

## Permissions, export, quotas
- Repo rights: `read` (exposes full history incl. deleted files — keep confidential subprojects separate), `write`, `commit`, `branch`, `merge`, `manage`.
- `repo_export` = git-fast-import stream (≤ 100 MiB export, ≤ 16 MiB metadata); no git clone/push transport; native hashes ≠ imported git object IDs.
- Links: repo download/export URLs expire **15 min** (vault 1 h). Limits: 100 projects/account, 2,000 files/snapshot, 100 changes/batch, 20 workspaces/identity/project, 10,000 commits/project.
