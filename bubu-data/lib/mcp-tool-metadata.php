<?php
/** Documentation and result contracts for the existing MCP operations. */
final class MCPToolMetadata
{
    public static function decorate(array $tool): array
    {
        $name = $tool['name'];
        $descriptions = self::descriptions();
        if (!isset($descriptions[$name])) {
            throw new LogicException('Missing MCP documentation: ' . $name);
        }
        $tool['description'] = $descriptions[$name];
        $tool['inputSchema'] = self::describeSchema($tool['inputSchema'], $name);
        $readOnly = in_array($name, [
            'repo_list', 'repo_grants', 'repo_branches', 'repo_workspaces', 'repo_files',
            'repo_read_file', 'repo_download', 'repo_status', 'repo_diff', 'repo_log',
            'repo_requests', 'repo_request_get', 'repo_merge_preview', 'repo_export',
            'folders_list', 'files_stat', 'files_read_text', 'files_list', 'files_read',
        ], true);
        $destructive = in_array($name, [
            'repo_settings', 'repo_grant', 'repo_branch_protect', 'repo_workspace_discard',
            'repo_apply_changes', 'repo_delete', 'repo_rebase', 'repo_restore', 'repo_review',
            'repo_request_refresh', 'repo_request_close', 'repo_merge',
            'folders_move', 'folders_delete', 'files_write_text', 'files_move', 'files_delete',
            'files_upload',
        ], true);
        $tool['annotations'] = [
            'readOnlyHint' => $readOnly,
            'destructiveHint' => $destructive,
            'idempotentHint' => $readOnly,
            'openWorldHint' => $name === 'files_upload_url',
        ];
        $tool['outputSchema'] = self::outputSchema($name);
        return $tool;
    }

    private static function descriptions(): array
    {
        return [
            'repo_list' => 'List native BUBU repositories visible to this identity, without changing them. Returns repositories with IDs, names, scopes and settings. Use its IDs for repo_* operations; files_list instead lists unversioned Vault files. Visibility requires an active account, an explicit repository grant and a compatible assigned folder. There is no pagination.',
            'repo_create' => 'Create a native versioned repository, its initial commit and protected main branch. Returns repository and initial head. An agent needs can_repo_create and receives grants on its new repository; its assigned Vault folder determines scope. This does not import Vault files: use repo_checkout then repo_import_vault. Duplicate names are rejected.',
            'repo_settings' => 'Update a repository name, description, archive state or independent-approval requirement; omitted settings retain their values. Requires repository manage permission. Returns the updated repository. Archiving prevents subsequent content mutations and can be reversed here. A zero approval requirement permits merges without independent approval; changing it changes the review policy.',
            'repo_grants' => 'Read the explicit permission grants for one repository without changing them. Returns grants including agent IDs and permission flags. This shared owner-API operation is unavailable to MCP agent credentials, which receive a permission error. The account owner manages grants in the browser; repo_grant changes them.',
            'repo_grant' => 'Replace or remove one agent\'s explicit repository grant. Only the account owner may do this in the browser/owner API; MCP agent credentials are rejected. The supplied permission object is the complete set: omitted rights become false and an empty set removes the grant. Returns ok. It does not change Vault permissions or grant access outside the agent folder.',
            'repo_branches' => 'Read branch names, head commit IDs, protection flags and immutable tags in a repository. Requires repository read access and returns branches and tags without changing them. Use a branch head for expected_head, repo_log for commit history, and repo_files for a revision\'s file manifest. This is not a Vault directory listing.',
            'repo_branch_create' => 'Create an unprotected working branch at an existing commit. Requires repository branch permission and an unarchived repository. Returns name and head. An explicit commit_id takes precedence over from_branch; otherwise from_branch defaults to main. Existing or structurally conflicting names fail. Use repo_checkout next; this does not create a workspace.',
            'repo_branch_protect' => 'Set whether a repository branch rejects direct commits. Requires repository manage permission and an unarchived repository; returns ok. Protection routes changes through a change request and repo_merge. It does not set the independent-review count: use repo_settings.required_approvals. Setting protected=false allows appropriately permitted identities to commit directly.',
            'repo_tag' => 'Create an immutable lightweight BUBU repository tag at an existing commit. Requires repository branch permission and an unarchived repository. Returns name and head; duplicate or structurally conflicting reference names fail. Use repo_branches to inspect tags. This operation neither edits GitHub tags nor publishes a release.',
            'repo_checkout' => 'Create a new private workspace for this identity from a branch, defaulting to main. Requires repository write permission and an unarchived repository. Returns workspace_id, branch, base_head, workspace_version and file count. Retain the version for staged changes and use repo_status before committing. Calling again creates another workspace rather than selecting an existing one.',
            'repo_workspaces' => 'List this identity\'s private workspaces in one repository without changing them. Requires repository read access. Returns workspaces with id, branch, base_head, version and update time, newest first. Other identities\' workspaces are excluded and there is no pagination. Use repo_status for current branch head and staged changes; repo_checkout creates a workspace.',
            'repo_workspace_discard' => 'Permanently discard this identity\'s private workspace and its unreferenced staged objects. Requires repository write permission, an unarchived repository and an exact expected_version. Returns ok; a stale version is rejected without discarding it. Commits and branch history remain intact. Use repo_status to inspect the workspace before discarding it.',
            'repo_files' => 'Read a native repository revision\'s file manifest, optionally limited by path prefix. Select exactly one workspace_id, commit_id or branch; omission selects main. Requires repository read access. Returns commit_id, optional workspace_version and files with paths and object metadata, not file bodies. Use repo_read_file for content, repo_diff for changes, or files_list for the separate Vault.',
            'repo_read_file' => 'Read one versioned repository file as UTF-8 or Base64, up to 1 MiB. Requires repository read access. Select one workspace, commit or branch; the default is main. Returns path, hash, mode, size, encoding, content and revision metadata without modifying anything. Binary data needs encoding=base64; use repo_download for a signed URL or larger objects.',
            'repo_download' => 'Issue a 15-minute signed HTTPS download URL for one exact versioned repository file. Requires repository read access; live credentials and grants are checked again on download. Select one workspace, commit or branch, default main. Returns url and Unix expires without changing the repository. Use repo_read_file for inline content. Fetching the URL requires the DATA installation\'s HTTPS file endpoint.',
            'repo_status' => 'Read this identity\'s private workspace status without file bodies or mutations. Requires repository read access. Returns workspace_id, branch, base_head, current_head, workspace_version and changed paths. Use it to obtain fresh concurrency values before repo_apply_changes, repo_commit or repo_rebase. Use repo_files to list the entire manifest and repo_diff for bounded content previews.',
            'repo_apply_changes' => 'Atomically stage put, delete, move or copy operations in this identity\'s private repository workspace. Requires write permission, an unarchived repository and exact expected_version. Returns the updated workspace version and file count. Folder deletion requires recursive=true when nonempty. This changes neither Vault files nor the branch head; inspect with repo_diff, then save with repo_commit.',
            'repo_diff' => 'Read bounded text previews and object metadata for changes between two repository commits, or between an own workspace and its base commit. Requires repository read access. workspace_id selects workspace mode; otherwise both from_commit and to_commit are required. Returns changes; binary entries use metadata and previews may be truncated. No workspace, commit or Vault file is modified.',
            'repo_commit' => 'Save an own workspace as a new immutable repository commit and advance its unprotected branch. Requires commit permission plus exact expected_version and expected_head. Returns commit, updated workspace_version and base_head. Protected branches require a working branch followed by a change request and repo_merge. Stale values fail without advancing the branch; reconcile state after an unacknowledged write.',
            'repo_log' => 'Read the repository commit graph, including both parents of merges. Requires repository read access and performs no mutation. commit_id selects the starting commit; otherwise branch defaults to main. Returns commits, start_commit, has_more and next_offset. limit defaults to 50 and offset to zero; use next_offset only while the same starting commit is retained.',
            'repo_delete' => 'Permanently remove an archived native BUBU repository, its history and associated records after exact name confirmation. Only the account owner may call this through the browser/owner API; MCP agent credentials are rejected. Returns ok. This does not delete the assigned Vault folder or a GitHub repository. To retain history while preventing writes, archive it with repo_settings.',
            'repo_rebase' => 'Reconcile an own staged workspace with its current branch head. Requires repository write permission, an unarchived repository and exact expected_version and expected_head. Returns rebased=false with conflicts when unresolved, leaving staged state unchanged; success returns updated workspace metadata. Conflict choices refer to workspace source versus branch target. This does not create a commit; use repo_commit afterward.',
            'repo_restore' => 'Replace an own workspace\'s staged tree with an earlier repository commit. Requires write permission, an unarchived repository and exact expected_version. Returns updated workspace metadata. This replaces current staged changes while preserving immutable history and the branch head. Inspect with repo_diff and save with repo_commit; it is not a destructive history reset or a Vault restore.',
            'repo_import_vault' => 'Copy all files from the repository\'s assigned Vault folder into an own staged workspace, optionally under a destination prefix. Requires repository write permission, an unarchived repository and exact expected_version. Returns updated workspace metadata and imported count. Existing destination paths reject the whole import. Vault files remain unchanged; this is an explicit copy, not ongoing synchronization.',
            'repo_requests' => 'Read up to the latest 200 repository change requests, newest first, including their status and pinned source/target heads. Requires repository read access and performs no mutation. Returns requests; there is no offset parameter. Use repo_request_get for one request\'s diff and reviews, repo_request_create to propose a merge, or repo_review to record a vote.',
            'repo_request_create' => 'Open a change request between distinct repository branches with different heads. Requires write permission and an unarchived repository. Returns request, including its ID and pinned source_head and target_head. It does not merge or approve anything. Use repo_request_get for review context, then an independent identity can use repo_review when the configured policy requires approval.',
            'repo_request_get' => 'Read one repository change request by its request_id, obtained from repo_requests or repo_request_create. Requires repository read access and changes no state. Returns request, outdated, bounded changes and reviews for its pinned heads. Use this before repo_review or repo_merge_preview; repo_requests lists requests and repo_review records a vote. Refresh outdated heads before collecting new approvals.',
            'repo_request_refresh' => 'Refresh an open change request\'s pinned heads to the current source and target branches. Requires repository write permission and the request author identity, or manage permission for another author\'s request. Returns request. Earlier reviews remain recorded but no longer approve changed heads. Use repo_request_get to inspect and collect fresh reviews before merging.',
            'repo_request_close' => 'Close an open repository change request without merging or changing either branch. Requires write permission and the request author identity, or manage permission for another author\'s request. Returns request with closed status; an already closed request is rejected. This interface does not reopen requests. Use repo_merge for an approved merge instead.',
            'repo_review' => 'Record an approval, change request or comment against the exact pinned source and target heads of an open change request. Requires repository read permission and an unarchived repository. Returns ok; mismatched heads fail. Reviews are persisted, not read-only. The author\'s own approval does not count as independent approval. Obtain IDs and current heads from repo_request_get first.',
            'repo_merge_preview' => 'Read a three-way merge analysis for an open repository change request without applying it. Requires repository read access. Returns the common base, pinned source_head and target_head, and conflicting paths. Outdated pinned heads are rejected. Use repo_request_get for the review discussion; use repo_merge with expected heads to actually merge after required reviews.',
            'repo_merge' => 'Merge an open repository change request atomically and preserve both parent commits. Requires merge permission, an unarchived repository, exact expected source/target heads and the configured independent approvals. Returns merged=true with commit on success, or merged=false with conflicts without applying them. Resolve each conflict explicitly, preview with repo_merge_preview, and reconcile state before retrying an unacknowledged merge.',
            'repo_export' => 'Issue a 15-minute signed HTTPS URL for portable Git fast-import history, branches, tags and file modes. Requires repository read access and validates export limits before returning url, expires and format. The repository remains unchanged; there is no server-side Git clone or push. Use repo_download for a single file. Retrieving the export requires the installation\'s HTTPS download endpoint.',
            'folders_list' => 'List immediate child folders in the assigned Vault root or a relative subfolder. Requires Vault read permission and returns folder plus folders with relative paths. It does not list repository revisions or modify data. Use files_list for files, including descendants; use repo_files for versioned project paths. A missing folder is an error.',
            'folders_create' => 'Create a folder within the assigned Vault root. Requires write and manage permissions. recursive=true creates missing parents and accepts an already existing path; otherwise the parent must exist and duplicates fail. Returns ok with folder or path. The assigned root is protected. Use repo_apply_changes for versioned repository files, whose directories are implicit.',
            'folders_move' => 'Move or rename an entire Vault folder subtree within the assigned root. Requires write and manage permissions. Returns ok and the destination path; existing destinations, directory merges and moving the assigned root are rejected. Nested files move with the folder. Use files_move for a single Vault file or repo_apply_changes for versioned repository paths.',
            'folders_delete' => 'Permanently delete a Vault folder within the assigned root. Requires delete permission; nonempty folders require recursive=true. Returns ok. The assigned root is protected, and removed contents have no application undo. Use files_delete for one file. This does not remove a repository or its immutable history.',
            'files_stat' => 'Read Vault file metadata or folder status within the assigned root. Requires read permission and returns type and path, plus file metadata where applicable; root status includes permission flags. It returns no file body and changes nothing. Use files_read_text for inline text, files_read for a signed download, or files_list for discovery.',
            'files_read_text' => 'Read one Vault file as UTF-8 text up to 1 MiB without changing it. Requires read permission and returns path, text and hash. Binary, NUL-containing or oversized files are rejected; use files_read for a signed download instead. The hash can guard a later files_write_text. Use repo_read_file for a versioned repository file.',
            'files_write_text' => 'Create or replace one UTF-8 Vault text file within the assigned root. Requires write permission; replacing an existing file also requires overwrite=true and delete permission. Returns ok and stored metadata including hash and size. expected_hash prevents replacing changed bytes. Existing paths are rejected by default. This updates Vault storage, not a repository workspace or commit.',
            'files_move' => 'Move or rename one Vault file within the assigned root. Requires write and manage permissions. Returns ok and destination path; the destination parent must exist and collisions fail without replacement. File bytes are retained. Use files_copy to retain the original path, folders_move for a subtree, or repo_apply_changes for versioned files.',
            'files_copy' => 'Copy one Vault file to a new relative destination while retaining the source. Requires read and write permissions. Returns ok with copied file metadata. The destination parent must exist and an existing destination is rejected; this does not silently overwrite data. Use files_move to rename, or repo_import_vault to copy Vault files into a repository workspace.',
            'files_delete' => 'Permanently delete exactly one Vault file by relative path. Requires delete permission and returns ok. Missing files and folder paths fail; file deletion has no application undo. Use folders_delete for a subtree. This does not alter versioned repository objects or history, even if they were previously imported from this file.',
            'files_list' => 'List Vault files in the assigned root, including descendants, optionally filtered to a relative folder. Requires read permission and changes no data. Returns folder, files and count; there is no pagination. Use a returned path/name to read a file, folders_list for immediate subfolders, or repo_files for a repository revision.',
            'files_read' => 'Issue a one-hour signed HTTPS download URL for one exact Vault file. Requires read permission; access is checked again when the URL is fetched. Returns url, mime, size and expires without changing the file. Use files_read_text for UTF-8 content up to 1 MiB, or repo_download for a versioned repository file. Fetching requires the DATA HTTPS download endpoint.',
            'files_upload' => 'Store Base64-decoded bytes as one Vault file, up to the configured ordinary-upload limit, normally 5 MiB. Requires write permission; overwrite=true also requires delete permission. Returns ok, hash, size, name and mime. Put any relative destination directory in name. Use files_upload_url to fetch a public HTTPS source or files_upload_session for streamed/chunked uploads.',
            'files_upload_url' => 'Fetch a public HTTPS URL and create a Vault file up to the configured ordinary-upload limit, normally 5 MiB. Requires write permission, server cURL and public IPv4; redirects, credential-bearing URLs and nonpublic destinations are rejected. Returns ok and stored file metadata. Existing file names are rejected. Use files_upload for local Base64 bytes or files_upload_session for streaming.',
            'files_upload_session' => 'Create a signed Vault upload session, requiring write permission. Returns artifact_id, upload_url, expires and limits. Up to 5 MiB uses one HTTPS PUT; larger files up to 5 GiB return chunks-v1 with 4 MiB parts and resume information. Upload bytes through the DATA HTTPS endpoint, then call files_upload_finalize. Prefer files_upload for small Base64 content.',
            'files_upload_finalize' => 'Finalize this agent\'s completed signed Vault upload and move its quota charge to the saved file. Requires live write permission; expires, destination collisions, incomplete chunks and checksum mismatches are rejected. Supply artifact_id from files_upload_session. Small-upload results include hash/size/name; chunked results include file and sha256. This does not transfer missing bytes; reconcile stored state before retrying an uncertain completion.',
        ];
    }

    private static function describeSchema(array $schema, string $tool, string $parent = ''): array
    {
        if (isset($schema['properties'])) {
            $props = (array) $schema['properties'];
            foreach ($props as $key => $value) {
                $value['description'] = self::parameter($tool, $key, $parent);
                $props[$key] = self::describeSchema($value, $tool, $key);
            }
            $schema['properties'] = $props === [] ? (object) [] : $props;
        }
        if (isset($schema['items'])) {
            $schema['items'] = self::describeSchema($schema['items'], $tool, $parent);
        }
        if (isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
            $schema['additionalProperties']['description'] =
                'For this exact conflicted relative path, choose source, target or delete; see the resolutions parameter.';
        }
        return $schema;
    }

    private static function parameter(string $tool, string $key, string $parent): string
    {
        if ($parent === 'permissions') {
            return match ($key) {
                'read' => 'Allow repository metadata, history and file reads; does not grant Vault read access.',
                'write' => 'Allow own workspaces, staged edits and change-request creation; does not allow saving commits.',
                'commit' => 'Allow saving an own workspace on an unprotected branch, subject to version/head checks.',
                'branch' => 'Allow creating repository branches and immutable tags.',
                'merge' => 'Allow merging change requests after the configured review and head checks pass.',
                'manage' => 'Allow repository settings, branch protection and management of other authors\' open requests.',
                default => throw new LogicException('Undocumented repository right: ' . $key),
            };
        }
        if ($parent === 'changes') {
            return match ($key) {
                'op' => 'Staged operation: put content, delete a path, move a path or copy a path; the batch is atomic.',
                'path' => 'Source or target relative project path. POSIX slashes only; no absolute path, backslash, .git, dot segments or traversal; runtime limit is 1024 UTF-8 bytes.',
                'content' => 'For put: UTF-8 text or Base64 selected by encoding. Decoded object size must not exceed the configured repository object limit, normally 5 MiB.',
                'encoding' => 'For put: text by default, or strict base64 for binary bytes; this describes content, not filename encoding.',
                'mode' => 'For put: Git file mode 100644, executable 100755 or stored symbolic-link data 120000; stored code and links are not executed.',
                'destination' => 'For move/copy: complete new relative project path including its filename; required by the selected operation.',
                'recursive' => 'For delete: explicitly allow deleting a nonempty path prefix; defaults to false.',
                default => throw new LogicException('Undocumented change field: ' . $key),
            };
        }
        if ($key === 'name') {
            if (in_array($tool, ['repo_branch_create', 'repo_tag'], true)) {
                return 'New branch/tag reference, at most 100 characters; starts with a letter or digit, then letters, digits, dot, underscore, slash or hyphen. No HEAD, dot segments, empty segments, leading dots, .lock suffix or conflicting reference prefix.';
            }
            return str_starts_with($tool, 'repo_')
                ? 'Repository display name, at most 100 UTF-8 bytes, unique within the account; nonblank and without control characters or angle brackets.'
                : 'Destination file path relative to the assigned Vault root, including filename and any existing subdirectories; cannot escape the root or end in a slash.';
        }
        if ($key === 'path') {
            return str_starts_with($tool, 'repo_')
                ? 'Exact relative project file path; POSIX slashes, no absolute path, .git, backslash or traversal. Runtime limit is 1024 UTF-8 bytes; path components are at most 255 bytes.'
                : 'Exact Vault path relative to the assigned agent root. Slash means that root for folder listing and stat; file operations require a file path. Absolute installation paths and traversal are not accepted.';
        }
        if ($key === 'folder') {
            return $tool === 'files_upload'
                ? 'Compatibility field: keep / or omit. The upload target is determined by name relative to the assigned root; this field does not retarget the upload.'
                : 'Relative folder within the assigned Vault root; / is the default. Filters the recursive file listing to that folder and its descendants.';
        }
        if ($key === 'prefix') {
            return $tool === 'repo_import_vault'
                ? 'Optional destination path prefix inside the workspace, for example imported. All files in the repository-assigned Vault folder are copied beneath it; this is not a source filter.'
                : 'Optional relative path prefix used to filter returned repository file paths; omitted or empty returns the full manifest.';
        }
        if ($key === 'commit_id') {
            return in_array($tool, ['repo_files', 'repo_read_file', 'repo_download'], true)
                ? 'Immutable commit ID from repo_log or repo_commit; mutually exclusive with workspace_id and branch.'
                : 'Existing immutable commit ID from repo_log or repo_commit. For branch creation or log traversal it takes precedence over the optional branch selector.';
        }
        if ($key === 'branch') {
            return 'Repository branch name from repo_branches; defaults to main where optional. For revision reads, use at most one of branch, commit_id and workspace_id; for repo_log an explicit commit_id takes precedence.';
        }
        if ($key === 'workspace_id') {
            return 'Own private workspace ID from repo_checkout.workspace_id or repo_workspaces.workspaces[].id. For revision reads it excludes commit_id/branch; for repo_diff it selects workspace-versus-base mode.';
        }
        return match ($key) {
            'repo_id' => 'Native BUBU repository ID from repo_list.repositories[].id or repo_create.repository.id; not a GitHub repository name or URL.',
            'description' => 'Repository description, at most 4000 UTF-8 bytes; omit to keep the current value when updating settings.',
            'scope_path' => 'Owner-API Vault scope. MCP agents always use their assigned Vault folder regardless of this value; omit it for agent-created repositories.',
            'archived' => 'True disables repository content mutations; false unarchives it. Omission retains the current state; archived history remains readable.',
            'required_approvals' => 'Required independent approvals, 0 to 5. Zero requires none; the request author\'s own approval does not count. Omission retains current policy.',
            'agent_id' => 'Existing agent ID from the account owner\'s agent list or repo_grants. The agent must belong to the same account and contain this repository\'s Vault scope.',
            'permissions' => 'Complete replacement permission set, not a partial update. Omitted rights are disabled; all false or an empty object revokes the grant. Owner-only.',
            'from_branch' => 'Existing branch whose current head is used for the new branch; defaults to main and is ignored when commit_id is supplied.',
            'protected' => 'True rejects direct repo_commit calls to this branch; false allows them when grants and concurrency checks permit. Independent approvals are configured separately.',
            'expected_version' => 'Exact current workspace_version from repo_checkout, repo_status or the latest staged-write response. It is not the application version; stale values fail without changing staged state.',
            'changes' => 'Ordered atomic batch of 1 to 100 put/delete/move/copy operations. All paths stay within this workspace; a failed operation rolls back the batch.',
            'from_commit' => 'Existing older/base commit ID for repo_diff commit mode; to_commit is also required. Ignored when workspace_id selects workspace mode.',
            'to_commit' => 'Existing comparison commit ID for repo_diff commit mode; from_commit is also required. Ignored when workspace_id is supplied.',
            'expected_head' => 'Exact current branch-head commit ID from repo_status.current_head or repo_branches. Used to reject an intervening branch advance; refresh status before reconciling.',
            'message' => 'Commit or merge message, at most 4000 UTF-8 bytes. Commit requires a value; merge may use its default message.',
            'author_name' => 'Optional display author name for the saved commit, at most 200 UTF-8 bytes. The separately recorded producer actor remains the authenticated identity.',
            'author_email' => 'Optional syntactically valid author email for export; angle brackets and line breaks are rejected. It does not change identity, ownership or permissions.',
            'limit' => 'Maximum returned commit count, 1 to 200; default 50. Traverses the commit graph from start_commit.',
            'offset' => 'Number of graph entries to skip, default 0. Continue with next_offset against the same starting commit to avoid pagination drift.',
            'confirm_name' => 'Exact current repository name, including case, required in addition to prior archiving for permanent owner-only deletion.',
            'resolutions' => $tool === 'repo_rebase'
                ? 'Map of exact conflicted paths to source (own staged workspace), target (current branch) or delete. Omission leaves conflicts explicit and does not apply the rebase.'
                : 'Map of exact conflicted paths to source (request source branch), target (request target branch) or delete. Unresolved conflicts return merged=false without applying a merge.',
            'source' => 'Existing source branch name from repo_branches, with proposed changes; must differ from target and point to a different commit.',
            'target' => 'Existing destination branch name from repo_branches, usually main; the change request pins its current head for review.',
            'title' => 'Nonblank change-request title, at most 200 UTF-8 bytes, without control characters or angle brackets.',
            'body' => 'Optional change-request or review explanation, at most 4000 UTF-8 bytes; omit for an empty body.',
            'request_id' => 'Native change-request ID from repo_requests.requests[].id or repo_request_create.request.id; not a GitHub pull-request number.',
            'expected_source' => 'Exact pinned request.source_head from repo_request_get; changed source heads require refreshing the request and collecting new reviews.',
            'expected_target' => 'Exact pinned request.target_head from repo_request_get; changed target heads require refreshing the request and collecting new reviews.',
            'vote' => 'Persisted review vote: approve, changes or comment. Only the latest applicable review per active reviewer counts for the exact pinned heads.',
            'encoding' => 'Inline content format: UTF-8 text by default or base64 for binary repository bytes; both retain the 1 MiB inline-read limit.',
            'destination' => 'Complete new Vault path relative to the assigned root, including name. The destination parent must exist and an existing destination is rejected.',
            'recursive' => $tool === 'folders_create'
                ? 'Default false requires an existing parent and a new folder. True creates missing parents and accepts existing folders within the assigned root.'
                : 'Default false permits only an empty folder. True explicitly permits deletion of its full subtree; the assigned root remains protected.',
            'content' => 'UTF-8 text bytes to save, within the configured ordinary file-size limit. The parent folder must exist; use files_upload for binary data.',
            'expected_hash' => 'Optional lowercase SHA-256 from files_read_text/files_stat. If the current bytes differ, reject the write without replacement; combine with overwrite=true for an existing file.',
            'overwrite' => $tool === 'files_upload'
                ? 'Default false rejects an existing file. True explicitly permits replacement and requires Vault delete permission even if the destination does not yet exist.'
                : 'Default false rejects an existing file. True explicitly permits replacement; replacing an existing file additionally requires Vault delete permission.',
            'bytes' => 'Strict Base64 for the complete file body. Decoded length must fit the configured ordinary-upload limit, normally 5 MiB; use a signed upload session for larger or streamed bodies.',
            'url' => 'Public HTTPS source URL without userinfo or redirects, using port 443. DNS/IP checks reject private or reserved destinations; the server fetches the body with certificate validation enabled.',
            'size' => 'Expected positive file length in bytes, excluding Base64 overhead; up to 5 GiB subject to account quota and the selected upload protocol.',
            'mime' => 'Optional MIME type hint, default application/octet-stream, at most 255 bytes without control characters.',
            'artifact_id' => 'Upload ID returned by files_upload_session: ul_ for a single PUT or lu_ for chunks-v1. It must belong to this current agent and account.',
            'sha256' => 'Optional expected whole-file lowercase SHA-256, exactly 64 hexadecimal characters. Completion rejects a mismatch; this is not a per-chunk digest.',
            default => throw new LogicException('Missing MCP parameter documentation: ' . $tool . '.' . $key),
        };
    }

    private static function outputSchema(string $name): array
    {
        $s = ['type' => 'string'];
        $n = ['type' => 'integer'];
        $b = ['type' => 'boolean'];
        $o = ['type' => 'object', 'additionalProperties' => true];
        $a = ['type' => 'array', 'items' => $o];
        $workspace = ['workspace_id' => $s, 'workspace_version' => $n, 'base_head' => $s, 'files' => $n];
        $link = ['url' => ['type' => 'string', 'format' => 'uri', 'description' => 'Signed DATA HTTPS URL; requires the installation file endpoint.'], 'expires' => ['type' => 'integer', 'description' => 'Expiry as Unix seconds.']];
        $spec = match ($name) {
            'repo_list' => [['repositories' => $a], ['repositories']],
            'repo_create' => [['repository' => $o, 'head' => $s], ['repository', 'head']],
            'repo_settings' => [['repository' => $o], ['repository']],
            'repo_grants' => [['grants' => $a], ['grants']],
            'repo_branches' => [['branches' => $a, 'tags' => $a], ['branches', 'tags']],
            'repo_branch_create', 'repo_tag' => [['name' => $s, 'head' => $s], ['name', 'head']],
            'repo_checkout' => [$workspace + ['branch' => $s], array_keys($workspace)],
            'repo_workspaces' => [['workspaces' => $a], ['workspaces']],
            'repo_files' => [['commit_id' => $s, 'workspace_version' => ['type' => ['integer', 'null']], 'files' => $a], ['commit_id', 'workspace_version', 'files']],
            'repo_read_file' => [['path' => $s, 'hash' => $s, 'mode' => $s, 'size' => $n, 'encoding' => $s, 'content' => $s, 'commit_id' => $s, 'workspace_version' => ['type' => ['integer', 'null']]], ['path', 'hash', 'mode', 'size', 'encoding', 'content']],
            'repo_download' => [$link, ['url', 'expires']],
            'repo_export' => [$link + ['format' => $s], ['url', 'expires', 'format']],
            'repo_status' => [$workspace + ['branch' => $s, 'current_head' => $s, 'changes' => $a], ['workspace_id', 'branch', 'base_head', 'current_head', 'workspace_version', 'changes']],
            'repo_apply_changes', 'repo_restore' => [$workspace, array_keys($workspace)],
            'repo_import_vault' => [$workspace + ['imported' => $n], array_keys($workspace + ['imported' => $n])],
            'repo_diff' => [['changes' => $a], ['changes']],
            'repo_commit' => [['commit' => $o, 'workspace_version' => $n, 'base_head' => $s], ['commit', 'workspace_version', 'base_head']],
            'repo_log' => [['commits' => $a, 'has_more' => $b, 'next_offset' => $n, 'start_commit' => $s], ['commits', 'has_more', 'next_offset', 'start_commit']],
            'repo_rebase' => [$workspace + ['rebased' => $b, 'conflicts' => $a, 'current_head' => $s], ['rebased']],
            'repo_requests' => [['requests' => $a], ['requests']],
            'repo_request_create', 'repo_request_refresh', 'repo_request_close' => [['request' => $o], ['request']],
            'repo_request_get' => [['request' => $o, 'outdated' => $b, 'changes' => $a, 'reviews' => $a], ['request', 'outdated', 'changes', 'reviews']],
            'repo_merge_preview' => [['base' => $s, 'source_head' => $s, 'target_head' => $s, 'conflicts' => $a], ['base', 'source_head', 'target_head', 'conflicts']],
            'repo_merge' => [['merged' => $b, 'commit' => $o, 'base' => $s, 'source_head' => $s, 'target_head' => $s, 'conflicts' => $a], ['merged']],
            'folders_list' => [['folder' => $s, 'folders' => $a], ['folder', 'folders']],
            'folders_create' => [['ok' => $b, 'folder' => $o, 'path' => $s], ['ok']],
            'folders_move', 'files_move' => [['ok' => $b, 'path' => $s], ['ok', 'path']],
            'files_stat' => [['type' => $s, 'path' => $s, 'name' => $s, 'mime' => $s, 'size' => $n, 'hash' => ['type' => ['string', 'null']], 'permissions' => $o], ['type', 'path']],
            'files_read_text' => [['path' => $s, 'text' => $s, 'hash' => ['type' => ['string', 'null']]], ['path', 'text', 'hash']],
            'files_write_text', 'files_copy' => [['ok' => $b, 'id' => $s, 'path' => $s, 'name' => $s, 'mime' => $s, 'size' => $n, 'hash' => $s], ['ok', 'name', 'size', 'hash']],
            'files_list' => [['folder' => $s, 'files' => $a, 'count' => $n], ['folder', 'files', 'count']],
            'files_read' => [$link + ['mime' => $s, 'size' => $n], ['url', 'expires', 'mime', 'size']],
            'files_upload', 'files_upload_url' => [['ok' => $b, 'hash' => $s, 'size' => $n, 'name' => $s, 'mime' => $s], ['ok', 'hash', 'size', 'name', 'mime']],
            'files_upload_session' => [['artifact_id' => $s, 'upload_url' => $s, 'expires' => $n, 'max_size' => $n, 'protocol' => $s, 'chunk_size' => $n, 'size' => $n, 'status' => $s, 'parts' => $a, 'file' => ['type' => ['object', 'null']]], ['artifact_id', 'upload_url', 'expires', 'max_size']],
            'files_upload_finalize' => [['ok' => $b, 'hash' => $s, 'size' => $n, 'name' => $s, 'mime' => $s, 'file' => $o, 'sha256' => $s], ['ok']],
            'repo_grant', 'repo_branch_protect', 'repo_workspace_discard', 'repo_delete', 'repo_review', 'folders_delete', 'files_delete' => [['ok' => $b], ['ok']],
            default => throw new LogicException('Missing MCP output contract: ' . $name),
        };
        return ['type' => 'object', 'properties' => $spec[0], 'required' => $spec[1], 'additionalProperties' => true];
    }
}
