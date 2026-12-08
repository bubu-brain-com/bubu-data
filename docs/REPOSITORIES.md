# Projects and Git export

Projects keep versioned files in the same PHP/SQLite installation as the Vault. Use **Projects** in the browser or the `repo_*` MCP tools.

## Files, workspaces and versions

A project has a stable ID and an assigned source folder. Explicit agent grants cover the whole project and its history; the source folder must remain inside that agent’s current assigned folder. Each private workspace belongs to one identity.

Vault files and project files are separate. **Import from Files** copies eligible files from the assigned source folder into your workspace without overwriting existing project paths. Later Vault changes do not update a project automatically.

A saved version records file paths, SHA-256-addressed encrypted objects, file modes, author, message, timestamp and parent versions. Branches point to versions; tags retain a named version. Modes `100644`, `100755` and `120000` are stored metadata. The server does not execute files or follow a stored symbolic link.

History shows the recorded account or agent identity separately from the author name supplied with a version.

Use a working branch and workspace to stage changes. Each mutation includes the current workspace version. Saving a version also checks the expected branch head, so a concurrent change produces a conflict instead of silently replacing another writer’s work. History and staged objects count toward the account’s logical storage quota.

Use **Browse version** in History to inspect an immutable file tree. The page shows its exact version and disables edits. **New branch here** starts a working branch from that version; **Tag this version** gives it an immutable name. **Return to branch** restores the current branch view.

## Review and merge

A change request pins its source and target versions. A review applies to those exact versions. Refresh a request when either branch changes; approvals on different versions do not satisfy the updated request.

Protected branches reject direct workspace edits and commits. The project’s independent approval count is a separate setting. An author’s own approval does not count toward that requirement. A current request for changes blocks merge.

The request dialog loads a merge preview before enabling merge. It shows the pinned versions, the required approval count, and reviews marked as pinned or earlier versions. Eligible current reviewer access and required approvals are rechecked on the server when merging.

Merge compares the two versions with one unambiguous common ancestor. Content conflicts and file/folder conflicts require an explicit choice of source, target or deletion. There is no automatic line-by-line text merge. Ambiguous ancestry is rejected. Load conflicting version previews on demand, then choose which version to keep for each path. Binary or oversized files can be downloaded for review. Cancelling leaves the workspace unchanged. For combined content, edit the working branch, save a version and refresh the request.

**Restore into workspace** stages an earlier version as a new pending change. It preserves existing history. **Discard workspace** removes that workspace’s uncommitted changes. Reconcile an unknown result after a connection loss before repeating a mutation.

## Downloads and portability

The file view downloads one file or a selected/full ZIP or TAR archive. A workspace archive checks its expected version; a saved archive uses an immutable commit. Cross-folder selections list their full paths before download. Archive limits and account permissions still apply.

`repo_download` returns a short-lived URL for one exact file. `repo_export` returns a Git fast-import stream containing reachable history, file bytes, paths, modes, authors, parent links, branches and lightweight tags. The server needs no Git executable. Import the stream into a separate Git repository using [git fast-import](https://git-scm.com/docs/git-fast-import).

BUBU commit IDs and imported Git object IDs differ. Git clone, fetch, push and reverse import are not provided. An export is a portability format, not a complete service backup: account data, agent grants and private configuration require a consistent database backup.

## Tool contracts

The [repository tool schemas](repository-tool-schemas.json) describe the source defaults. Inspect the deployed endpoint’s `initialize` and `tools/list` responses before making requests. In code, `lib/repository-tools.php` is the contract source and `lib/repository.php` enforces authorization, transactions and conflicts.
