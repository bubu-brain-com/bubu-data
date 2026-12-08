# BUBU DATA — Technical Functional Specification

**Application:** BUBU DATA 2.3.7  
**Language:** US English  
**Scope:** Implemented functions, callable interfaces, dependencies, storage, authorization, operating requirements, and limits.

This document lists the implemented product behavior and its dependencies. The MCP inventory follows the contracts in `bubu-data/lib/mcp.php` and `bubu-data/lib/repository-tools.php`. Internal helpers are grouped by component; externally callable product functions are enumerated.

## Contents

- [1. System boundaries](#1-system-boundaries)
- [2. Required and optional dependencies](#2-required-and-optional-dependencies)
- [3. Architecture and persistence](#3-architecture-and-persistence)
- [4. Browser functions](#4-browser-functions)
- [5. Operator functions](#5-operator-functions)
- [6. Project/versioning behavior](#6-projectversioning-behavior)
- [7. Complete MCP inventory: 49 tools](#7-complete-mcp-inventory-49-tools)
- [8. Browser API and routes](#8-browser-api-and-routes)
- [9. Upload, download and recovery](#9-upload-download-and-recovery)
- [10. Authentication and OAuth](#10-authentication-and-oauth)
- [11. Limits and defaults](#11-limits-and-defaults)
- [12. Optional host and automatic operation](#12-optional-host-and-automatic-operation)
- [13. Optional Brain adapter and device transfer](#13-optional-brain-adapter-and-device-transfer)
- [14. Operation and failure semantics](#14-operation-and-failure-semantics)
- [15. Explicitly absent or separate functions](#15-explicitly-absent-or-separate-functions)
- [16. Source reference list](#16-source-reference-list)

## 1. System boundaries

| Component | Responsibility | Required for standalone DATA? |
| --- | --- | --- |
| BUBU DATA | Accounts, scoped agents, ordinary files, versioned projects, browser UI, MCP, native OAuth, downloads, exports, quotas, activity. | Yes: the application itself. |
| BUBU Brain | Original memory/source records and optional DATA version-link receipts. | No; independent service and data store. |
| Brain/DATA adapter | Process one prepared PNG/MP4/TXT project job and record its verified version link in Brain. | No; explicit Python invocation. |
| BUBU Media Exchange | Transfer published artifacts between configured devices and record verified receiver receipts. | No; separately installed companion service outside this DATA repository. |
| Optional local host | Run PHP through Node/PHP-WASM for explicitly allowed local-network peers. | No; native PHP hosting is an alternative. |
| MCP client | Invoke DATA tools with an agent credential. | Required only for agent access; browser use is independent. |

### Data ownership

1. **Files / Vault:** ordinary customer file storage.
2. **Projects:** independent versioned copies with branches, workspaces, commits, requests, and reviews.
3. **Brain:** separate source/memory records.
4. **Media Exchange:** explicit artifact transfer; it does not merge DATA databases.
5. Importing Files into a Project is explicit. Later changes are not automatically synchronized between these stores.
6. Use one authoritative DATA database for a project. Copying active SQLite/WAL files between two writers is not supported synchronization.

## 2. Required and optional dependencies

### 2.1 Native application

| Dependency | Requirement | Used by |
| --- | --- | --- |
| PHP | PHP 8.3 environment; 64-bit integers for the 5 GiB path. | All server-side functions. |
| PDO + PDO SQLite | SQLite driver and writable database/journal directory. | Accounts, files, projects, grants, OAuth state, quotas, activity, rate limits. |
| OpenSSL | PHP encryption support and AES-256-GCM fallback. | Secret/object encryption fallback and hosting-dependent HTTPS operations. |
| mbstring | UTF-8 validation/string handling. | Paths, text, schema validation, account handling. |
| fileinfo | MIME detection. | Upload metadata. |
| Standard PHP facilities | JSON, hash/HMAC, random bytes, sessions, filter validation, streams, filesystem locking. | Protocols, credentials, signatures, persistence and concurrency. |
| Web server/PHP handler | Correct document root, routing and header forwarding. | Browser, MCP, downloads, uploads, exports, native OAuth. |
| HTTPS + trusted certificate | Standard installation uses HTTPS and secure cookies. | Authentication, native OAuth and remote transport. |
| Private local filesystem | Sufficient capacity, reliable local file locks, service-account access. | SQLite, upload parts, immutable objects, leases, archives, sessions. |
| Private configuration | Domain/URL, 64-hex-character APP_SECRET, operator password hash, database path. | Startup, authentication, encryption, signatures and URL generation. |
| System clock | Adequately synchronized time. | TOTP, OAuth, expiry, leases, rate-limit windows. |

For Apache, the supplied configuration assumes **Apache 2.4.13+**, Authorization forwarding through `CGIPassAuth On`, and either the supplied `.htaccess` rules or equivalent server configuration. Extensionless OAuth discovery needs `mod_rewrite`.

Native PHP hosting needs no Node, npm, Python, separate database server, Git server, Brain account, or cloud account.

### 2.2 Conditional dependencies

| Dependency | Required for | Boundary |
| --- | --- | --- |
| PHP cURL | `files_upload_url` | Public HTTPS source, validated/pinned public IPv4, no redirects; no unpinned fallback. |
| Sodium | Preferred encryption backend | OpenSSL fallback exists. Retained encrypted data requires a compatible backend. |
| JavaScript-capable browser | Interactive UI | Dialogs, file/project operations, previews and forms. |
| Web Crypto + File/Blob APIs + sessionStorage | Browser chunk uploads/resume | Hash bounded slices; secure browser context; directory input support is browser-dependent. |
| TOTP authenticator | Operator/customer MFA | QR generation is local; no remote QR service. |
| Compatible MCP client | Agent use | Implemented stateless Streamable HTTP and supported Bearer/OAuth connection method. |
| Node >=24.18.0, npm >=11.16.0 | Optional host and development tooling | Not required by native PHP. |
| PHP-WASM packages 3.1.58 | Optional host and isolated PHP tests | `@php-wasm/node` and `@php-wasm/universal`; locked `ws` override 8.23.0. |
| Python >=3.10, standard library | Optional Brain adapter | No additional Python package dependency for that adapter. |
| Brain MCP endpoint | Optional source/version link | Authorized `bubu_lookup`, `bubu_session_start` and `bubu_write` operations. |
| Platform service manager | Automatic process startup/restart | Native web server service or supplied current-user macOS LaunchAgent. |
| Git executable on receiving machine | Import Git fast-import export | Not needed on the DATA server. |
| Separate Media Exchange installation | Automatic device artifact transfer | Own trust, credentials, formats, limits, storage and service configuration. |

### 2.3 Development-only packages

| Package | Version | Purpose |
| --- | --- | --- |
| `php-parser` | 3.7.0 | PHP parsing checks. |
| `css-tree` | 3.2.1 | CSS parsing checks. |
| `happy-dom` | 21.0.4 | Simulated DOM interactions. |
| `@php-wasm/node` | 3.1.58 | Isolated PHP execution. |
| `@php-wasm/universal` | 3.1.58 | PHP runtime/request integration. |
| `@modelcontextprotocol/sdk` | 1.32.1 | MCP transport/client checks. |
| `ws` override | 8.23.0 | Locked dependency override. |

The browser bundles `qrcode-generator 1.4.4` under its upstream MIT notice. Product source is MIT licensed; installed dependencies retain their own licenses.

## 3. Architecture and persistence

| Component | Function | State/dependency |
| --- | --- | --- |
| `bootstrap.php`, `lib/application.php` | Load private configuration and application/protocol identity. | `private/config.php`; version 2.3.7. |
| `lib/db.php` | SQLite connection, WAL, foreign keys, busy timeout, schema migration. | `private/data/vault.db`; current main schema 8. |
| `lib/auth.php`, `lib/totp.php` | Operator/customer password, TOTP and session lifecycle. | Account/operator records, encrypted TOTP, private sessions. |
| `lib/security.php`, `lib/http-security.php` | CSRF, paths, signatures, response policy, budgets. | APP_SECRET and rate-limit records. |
| `lib/credentials.php` | Resolve a current Bearer/OAuth credential into current agent rights. | Active account, agent and OAuth state. |
| `lib/vault.php`, `lib/file-management.php` | File/folder operations and authorization. | File rows and folder placeholders. |
| `lib/large-uploads.php` | Reservations, parts, status, completion, cancellation, recovery. | Large-upload/part rows and private temporary bytes. |
| `lib/upload-schema.php`, `upload.php` | Legacy signed PUT staging and quota. | Temporary upload rows/BLOBs. |
| `lib/file-objects.php` | Immutable chunk storage, read locks, references, leases, cleanup. | `large-uploads/`, `large-objects/`, `large-locks/`, `large-leases/` beneath private data. |
| `lib/file-response.php` | Attachment, HEAD, single-range and streaming. | Authorized BLOB/object and current permissions. |
| `lib/repository.php`, `lib/repository-tools.php` | Project contracts, rights, workspaces, history, reviews, merge, export. | Repository/object/commit/branch/tag/grant/workspace/request/review records. |
| `lib/repository-crypto.php`, `lib/crypto.php` | Authenticated encryption. | Stable APP_SECRET and compatible crypto backend. |
| `lib/repository-archive.php` | Bounded disk-backed ZIP/TAR generation. | Temporary disk and selected authorized bytes. |
| `lib/oauth-*.php`, `oauth.php` | Discovery, clients, consent, codes, tokens, refresh, revocation. | OAuth records, sessions and bound agents. |
| `lib/audit.php`, `lib/operator.php` | Activity and transactional administration. | Customer/operator audit records; durable deleted-account storage cleanup queue. |
| `lib/*-ui.php`, `assets/` | Render/operate the browser workspace. | Owner session, shared backend contracts, local assets. |
| `runtime/*.mjs` | Optional host, object stream and heartbeat worker. | Existing private profile/data, TLS, allowed peers and Node. |

Paths in this table are within `bubu-data/` unless `private/` or `runtime/` is stated.

### Encryption and representation

1. Small Vault files and accepted legacy temporary uploads are unencrypted SQLite BLOBs.
2. Large Vault objects and unfinished parts are unencrypted private filesystem bytes outside the web root.
3. Project object bytes use authenticated encrypted envelopes: Sodium `S1.` or AES-256-GCM `G1.`.
4. Project paths, manifests, branch names and review/account metadata are database records; object encryption is not full-database encryption.
5. TOTP secrets use server-side authenticated encryption. Preserve the crypto backend needed by retained secrets.
6. Passwords use PHP password hashing. Static agent secrets and OAuth tokens are resolved through stored hashes.
7. SHA-256 identifies/verifies file bytes; HMAC protects temporary capabilities.
8. The operator controls the server and keys. This is not end-to-end encryption against the operator.
9. Changing APP_SECRET without migration can make encrypted data unreadable.

## 4. Browser functions

Customer API mutations require the current active owner session and CSRF token. Product/help text is English; stored user filenames and content retain their original bytes/language.

| ID | Function | Behavior and dependencies |
| --- | --- | --- |
| UI-01 | Account activation | Verify operator-issued activation key and credentials, activate account, complete TOTP setup. |
| UI-02 | Customer sign-in | Password then TOTP, with session identity renewal; needs account, secret, session and clock. |
| UI-03 | Authenticator setup | Local secret/QR and code confirmation; requires authenticator and encryption. |
| UI-04 | Sign out | Protected sign-out action clears authentication. |
| UI-05 | Navigation | Files, Projects, Agents, Settings, Help; folder view belongs to Files. |
| UI-06 | Folder navigation | Tree, current path, folder search, direct navigation, optional subfolder inclusion. |
| UI-07 | Folder creation | Validated child creation and directory-upload parents. |
| UI-08 | Folder rename/move/delete | Literal paths, collision checks, assigned-root protection; depends on Vault/agent metadata. |
| UI-09 | File listing/search/sort | Name/path/type filtering, ordering, selection, details and empty states. |
| UI-10 | File/folder upload | Supported file/directory selection and destination. Positive-size files use chunks; zero-byte files use the small-upload path. |
| UI-11 | Upload recovery | Acknowledged progress, Pause, Retry upload, Discard unfinished upload; bounded SHA-256 and sessionStorage capability. |
| UI-12 | Destination protection | Normal uploads reject an existing destination rather than silently replacing it. |
| UI-13 | File rename/move/copy/delete | Exact item operations, no destination collision; large copies share immutable bytes but charge logical quota. |
| UI-14 | Text preview/edit | Valid UTF-8 up to 1 MiB; exact edits use expected content hash; explicit create/replace actions are separate. |
| UI-15 | Image preview | JPEG/PNG/GIF/WebP/AVIF up to 5 MiB; larger/other content remains downloadable. |
| UI-16 | Individual download | Authorized attachment, HEAD and one byte range; current owner or signed agent capability. |
| UI-17 | Selection archive | Selected/full Files or project snapshot as bounded ZIP/TAR; folders include descendants. |
| UI-18 | Agent management | Create/copy new credential, inspect/edit name/folder/file rights, remove agent. |
| UI-19 | Project access | Explicit per-agent project rights; owner-only grant management. |
| UI-20 | Storage display | Logical files/history/staging/reservations against allowance. |
| UI-21 | Password change | Verify current password and save a new hash. |
| UI-22 | Customer TOTP reset | Password-confirmed reset, leave authenticated state, require new setup. |
| UI-23 | Activity browsing | Customer-scoped records filtered by action/date. |
| UI-24 | Activity CSV | Up to 10,000 matching rows, UTC timestamps, spreadsheet-safe cells. |
| UI-25 | Help | Files, Projects, downloads, agents, account, recovery and keyboard guidance. |
| UI-26 | Keyboard/responsive UI | Accessible labels, focus-aware dialogs and keyboard navigation; not an accessibility certification. |
| UI-27 | Installable browser shell | Manifest/icons; service worker caches explicitly listed public assets only, not authenticated data/API/file content. |

## 5. Operator functions

Route: `/admin.php`. Operator identity is separate from customer/agent identity. Password, TOTP and protected forms apply.

| Action/function | Behavior | Dependencies |
| --- | --- | --- |
| `create_customer` | Create unactivated account, initial password hash, activation key, quota, plan label. | Operator; valid email, password >=8 characters, quota >=1 MiB. |
| `toggle_block` | Suspend/reactivate an activated account. | Current activation is rechecked by later operations. |
| `regenerate_activation` | Issue a new activation key. | Existing account and operator. |
| `update_storage_limit` | Change logical allowance. | Does not raise hard per-operation limits. |
| `update_plan` | Set starter/business/pro metadata. | No billing/subscription processor included. |
| `reset_customer_password` | Replace customer password hash. | Operator and valid password; no automatic email workflow. |
| `delete_customer` | Delete account-linked files, agents, projects, activity, upload and OAuth state; collect eligible private bytes. | Transactional database deletion and cleanup queue; operator audit retains account ID/action/time. Filesystem cleanup follows commit and reports pending work without undoing deletion. |
| `admin_reset_2fa` | Password-confirmed operator authenticator reset. | Fresh setup required. |
| Sign-in/setup/sign-out | Separate operator authentication lifecycle. | Configured password hash, encrypted TOTP, clock, session. |
| Operator history | Latest 50 completed administrative actions. | Account change and audit entry commit together. |

## 6. Project/versioning behavior

1. A project has a stable ID, name/description, assigned Vault source folder, archive flag and independent approval policy.
2. New projects start with a protected `main` branch.
3. Agent project rights are `read`, `write`, `commit`, `branch`, `merge` and `manage`. They are separate from file rights.
4. An explicit project grant covers its history. The assigned project folder must remain inside the agent's current file scope.
5. Workspaces belong to one authenticated identity and record base head and integer revision.
6. Staging supports atomic put/delete/move/copy operations on files/path prefixes with an exact expected workspace revision.
7. Commit checks expected workspace/base/branch head and atomically advances an unprotected branch.
8. Protected branches reject direct commits. Independent approval count is a separate setting, not implied by protection.
9. Stored versions retain paths, SHA-256-addressed encrypted objects, modes, parent links, message, author, authenticated actor and time.
10. Author text is distinct from the authenticated account/agent identity.
11. Branches point to versions; tags immutably name a version.
12. Import from Files copies eligible source-folder files into a workspace without overwriting existing project paths.
13. Restore stages an older snapshot as a new pending change; history remains intact.
14. Rebase reconciles a workspace with the expected current head; explicit source/target/delete choices resolve conflicts.
15. A change request pins exact source and target heads. Refresh updates those pins; old-head reviews no longer satisfy it.
16. Reviews are approve/changes/comment against exact current heads.
17. Independent approvals exclude the request author. Current reviewer eligibility is rechecked; a current request for changes blocks merge.
18. Required independent approvals are configurable from 0 to 5; zero requires no independent approval.
19. Merge preview computes ancestry/conflicting paths without mutation. Ambiguous merge ancestry is rejected.
20. Merge rechecks heads, rights and policy, applies explicit path resolutions and preserves both parents.
21. There is no automatic line-by-line text merge.
22. Discard removes that identity's pending workspace and eligible unreferenced staged objects.
23. Snapshot download uses an immutable commit or one exact workspace revision.
24. Git fast-import exports reachable history, files, parents, authors, paths, modes, branches and lightweight tags.
25. Stored modes 100644/100755/120000 are metadata. DATA does not execute programs or follow stored symlink contents.
26. Permanent project deletion is owner-only, requires archived state and exact-name confirmation.

## 7. Complete MCP inventory: 49 tools

### Shared contract

- Endpoint: `POST /mcp.php` with Bearer authentication and `Content-Type: application/json`.
- Advertised protocol: `2025-06-18`. Accepted protocol headers: `2025-03-26` and `2025-06-18`.
- JSON-RPC methods: `initialize`, `ping`, `tools/list`, `tools/call`.
- Stateless Streamable HTTP with JSON responses. No server-initiated SSE, durable MCP sessions, resource/prompt catalogs or JSON-RPC batches.
- Notifications return HTTP 202 without executing state-changing tools. GET/DELETE are not streaming/session channels.
- Successful tool data is encoded in MCP text content. Clients must inspect JSON-RPC errors and tool `isError`.
- Current account/credential/scope/rights are checked. Typed booleans must be booleans, not strings.
- Every project operation except list/create requires `repo_id`, explicitly listed below.
- All project-agent operations additionally require current explicit project read access; workspace operations require the caller's own workspace.
- `repo_grants`, `repo_grant` and `repo_delete` appear in the shared catalog but are owner-only. Normal MCP agent calls are denied; owner browser API calls can use them.
- Ordinary tool paths are relative to the agent's assigned root. `/` means that root for supported list/stat operations.
- Project paths are relative to the tree; traversal and `.git` paths are rejected.
- Signed URLs are temporary credentials, not permanent file identity.

### 7.1 Files and folders — 16 tools

| Tool | Required inputs | Optional inputs | Function | Rights / dependencies |
| --- | --- | --- | --- | --- |
| `folders_list` | None | `path` | List immediate child folders. Requires read permission. | File read |
| `folders_create` | `path` | `recursive` | Create folder inside assigned root. Requires write + manage. recursive creates missing parents. | File write + manage |
| `folders_move` | `path`, `destination` | None | Move or rename folder inside root. Cannot move the assigned root or merge into existing folders. Requires write + manage. | File write + manage |
| `folders_delete` | `path` | `recursive` | Delete folder. Non-empty requires recursive=true. Assigned agent roots are protected. Requires delete. | File delete |
| `files_stat` | `path` | None | Get metadata and hash, or root permissions. Requires read. | File read |
| `files_read_text` | `path` | None | Read UTF-8 file content up to 1 MiB. Use files_read for binary/large files. Requires read. | File read |
| `files_write_text` | `path`, `content` | `expected_hash`, `overwrite` | Create or replace UTF-8 coding/text files. overwrite=true requires write + delete. | File write; delete for replacement |
| `files_move` | `path`, `destination` | None | Move or rename a file without overwriting. Requires write + manage. | File write + manage |
| `files_copy` | `path`, `destination` | None | Copy a file without overwriting. Requires read + write. | File read + write; quota |
| `files_delete` | `path` | None | Permanently delete one file by exact relative path. Requires delete. | File delete |
| `files_list` | None | `folder` | List all files in the agent's assigned folder. | File read |
| `files_read` | `path` | None | Get a signed download URL for a file in the agent's folder. URL is valid for 1 hour. | File read |
| `files_upload` | `name`, `bytes` | `folder`, `overwrite` | Upload a file to the agent's folder. File content must be base64-encoded. | File write; delete for replacement; quota |
| `files_upload_url` | `name`, `url` | None | Upload a file to the agent folder by providing a URL. The server fetches the file from the URL and stores it. Use this instead of files_upload when you have a file URL. Max 5 MiB. | File write; cURL; public HTTPS; quota |
| `files_upload_session` | `name`, `size` | `mime` | Create a signed upload session, up to 5 GiB. Up to 5 MiB uses one PUT. Larger responses declare chunks-v1: PUT each 4 MiB part to upload_url&part=N with X-Chunk-SHA256, then finalize. GET upload_url resumes a chunk session. No whole-file Base64. | File write; existing parent; quota |
| `files_upload_finalize` | `artifact_id` | `sha256` | Finalize a side-channel upload. Verify that the file was uploaded correctly and store it in the Vault. | Original upload identity; current write; quota |

### 7.2 Projects — 33 tools

| Tool | Required inputs | Optional inputs | Function | Rights / dependencies |
| --- | --- | --- | --- | --- |
| `repo_list` | None | None | List repositories explicitly accessible to this identity. | Current project access |
| `repo_create` | `name` | `description`, `scope_path` | Create a native BUBU repository. Agent needs can_repo_create; scope is its assigned folder. Main starts protected. | Owner or can_repo_create; valid Vault scope; quota |
| `repo_settings` | `repo_id` | `name`, `description`, `archived`, `required_approvals` | Update repository metadata, archive state or required independent approvals. Requires manage. | Project manage |
| `repo_grants` | `repo_id` | None | Inspect agent grants. Account owner only. | Owner only |
| `repo_grant` | `repo_id`, `agent_id`, `permissions` | None | Set explicit repository permissions for an agent. Account owner only. No implicit inherited grant. | Owner only |
| `repo_branches` | `repo_id` | None | List branches, their heads/protection and tags. | Project read |
| `repo_branch_create` | `repo_id`, `name` | `commit_id`, `from_branch` | Create an independent branch at a known commit or branch. Requires branch permission. | Project branch |
| `repo_branch_protect` | `repo_id`, `branch`, `protected` | None | Enable/disable direct-commit protection. Requires manage. | Project manage |
| `repo_tag` | `repo_id`, `name`, `commit_id` | None | Create immutable lightweight tag at a commit. Requires branch permission. | Project branch |
| `repo_checkout` | `repo_id` | `branch` | Create a private workspace from a branch. Remember base_head and workspace_version. Requires write. | Project write; quota |
| `repo_workspaces` | `repo_id` | None | List only workspaces belonging to the calling identity. | Project read; own workspaces |
| `repo_workspace_discard` | `repo_id`, `workspace_id`, `expected_version` | None | Discard own workspace and unreferenced staged bytes. Requires write and exact version. | Project write; own workspace |
| `repo_files` | `repo_id` | `workspace_id`, `commit_id`, `branch`, `prefix` | List files at one workspace, immutable commit or branch. Directories are implicit path prefixes. | Project read; own workspace if selected |
| `repo_read_file` | `repo_id`, `path` | `workspace_id`, `commit_id`, `branch`, `encoding` | Read UTF-8 or base64 content up to 1 MiB. Use repo_download for larger files. | Project read |
| `repo_download` | `repo_id`, `path` | `workspace_id`, `commit_id`, `branch` | Issue a short-lived, permission-checked download URL for an exact file. | Project read |
| `repo_status` | `repo_id`, `workspace_id` | None | Get workspace base/head/version and changed paths without file contents. | Project read; own workspace |
| `repo_apply_changes` | `repo_id`, `workspace_id`, `expected_version`, `changes` | None | Atomically put/delete/move/copy files or path prefixes in own workspace. Requires write and expected workspace version. Non-empty folder delete needs recursive=true. | Project write; own workspace; quota |
| `repo_diff` | `repo_id` | `workspace_id`, `from_commit`, `to_commit` | Get bounded text previews or binary metadata for two commits or own workspace. | Project read; own workspace if selected |
| `repo_commit` | `repo_id`, `workspace_id`, `expected_version`, `expected_head`, `message` | `author_name`, `author_email` | Commit own changes only if branch and workspace match expected versions. Protected branches require a request/merge. | Project commit; own workspace; unprotected branch; quota |
| `repo_log` | `repo_id` | `branch`, `commit_id`, `limit`, `offset` | Read immutable commit graph, including merge parents. | Project read |
| `repo_delete` | `repo_id`, `confirm_name` | None | Permanently delete archived repository and all history. Account owner only; exact name confirmation required. | Owner only; archived |
| `repo_rebase` | `repo_id`, `workspace_id`, `expected_version`, `expected_head` | `resolutions` | Reconcile own staged changes with a new branch head. Requires write, exact workspace version and expected current head. Conflicts remain explicit. | Project write; own workspace |
| `repo_restore` | `repo_id`, `workspace_id`, `expected_version`, `commit_id` | None | Stage an older snapshot in own workspace; history remains immutable. Commit it as a new version. | Project write; own workspace; quota |
| `repo_import_vault` | `repo_id`, `workspace_id`, `expected_version` | `prefix` | Import files from the repository-assigned Vault folder into own workspace. No overwrite; requires write. | Project write; own workspace; source folder; quota |
| `repo_requests` | `repo_id` | None | List latest change requests with status and pinned heads. | Project read |
| `repo_request_create` | `repo_id`, `source`, `target`, `title` | `body` | Open a request between different branch heads. Requires write. | Project write; quota |
| `repo_request_get` | `repo_id`, `request_id` | None | Inspect request, pinned diff and reviews. | Project read |
| `repo_request_refresh` | `repo_id`, `request_id` | None | Refresh pinned heads after source/target advances; old approvals no longer apply. Author or manage. | Author or project manage |
| `repo_request_close` | `repo_id`, `request_id` | None | Close a request without merging. Author or manage. | Author or project manage |
| `repo_review` | `repo_id`, `request_id`, `expected_source`, `expected_target`, `vote` | `body` | Review exact source and target heads. Independent approvals exclude request author. Read permission required. | Project read on writable project; quota |
| `repo_merge_preview` | `repo_id`, `request_id` | None | Compute three-way merge base and conflicting paths without modifying data. | Project read; open request |
| `repo_merge` | `repo_id`, `request_id`, `expected_source`, `expected_target` | `message`, `resolutions` | Merge pinned heads atomically, preserving both parents. Requires merge permission and configured approvals. Resolve conflicts by source/target/delete choices; never silent overwrite. | Project merge; policy and heads; quota |
| `repo_export` | `repo_id` | None | Download portable git-fast-import history, branches, tags and file modes. No Git runtime on server required. | Project read |

### Structured fields

| Field | Contract |
| --- | --- |
| `expected_version` | Positive integer workspace revision from checkout/status/previous mutation. |
| `expected_head` | Exact expected branch/base commit for commit or rebase. |
| `expected_source` / `expected_target` | Exact pinned heads for review/merge. |
| `changes` | 1–100 objects; op/path required; put needs content, move/copy need destination. |
| Change `encoding` | text or base64. |
| Change `mode` | 100644, 100755 or 120000. |
| Change `recursive` | Explicit boolean for nonempty folder-prefix deletion. |
| `permissions` | Boolean read/write/commit/branch/merge/manage flags. |
| `resolutions` | Map path to source/target/delete; at most 2,000 entries. |
| `vote` | approve, changes or comment. |
| `required_approvals` | Integer 0–5. |
| `sha256` | Optional complete-file digest, 64 lowercase hex characters. |
| `overwrite` | JSON boolean; default false. |
| `expected_hash` | Earlier SHA-256 for text conflict detection. |
| MCP upload `name` | Can include a scoped relative destination; parent must exist. |
| MCP upload `size` | Positive integer byte count; 64-bit runtime for 5 GiB. |
| Browser upload `size` | Validated decimal string in a form request. |

## 8. Browser API and routes

### 8.1 Owner API actions

`POST /api.php` accepts form fields, validates active owner session and CSRF, and returns JSON. It is separate from the Bearer-authenticated MCP endpoint.

| Action | Function |
| --- | --- |
| `upload_capabilities` | Return exact file/chunk/inline limits. |
| `upload_start` | Reserve destination/size and return chunks-v1 capability; optional validated directory-relative path. |
| `create_folder` | Create a child folder. |
| `rename_folder` | Rename an existing folder. |
| `delete_folder` | Delete owner-selected folder, with protected-root checks. |
| `move_folder` | Move a literal path to validated destination. |
| `copy_file` | Copy exact file to an unoccupied destination. |
| `rename_file` | Rename exact file. |
| `move_file` | Move exact file to another folder. |
| `delete_file` | Delete exact file. |
| `read_text` | Read bounded UTF-8 and conflict hash. |
| `save_text_exact` | Save exact existing file with expected hash. |
| `save_text` | Create/save text with explicit replacement behavior. |
| `upload_file` | Bounded multipart upload, including zero-byte browser files. |
| `create_agent` | Create scoped credential and rights. |
| `update_agent` | Change agent name/folder/file rights. |
| `delete_agent` | Remove selected agent. |
| `get_agent` | Return editable agent metadata. |
| `change_password` | Verify current password and change hash. |
| `reset_2fa` | Password-confirmed authenticator reset/setup. |
| All 33 `repo_*` tools | Shared repository contract with JSON payload, executed as owner. |

### 8.2 Route inventory

| Route | Methods / authorization | Function |
| --- | --- | --- |
| `/`, `/index.php` | GET/POST, browser | Customer sign-in, activation, authenticator setup/verification, protected sign-out. |
| `/dashboard.php` | GET, owner | Files/folder view, Projects, Agents, Settings, Help. |
| `/admin.php` | GET/POST, operator | Operator lifecycle and account administration. |
| `/api.php` | POST, owner + CSRF | Owner JSON API. |
| `/mcp.php` | POST, Bearer | MCP JSON-RPC. |
| `/download.php` | GET/HEAD, owner or signed capability | File attachment and single-range transfer. |
| `/upload.php?t=…` | PUT, signed capability | Legacy small-body staging. |
| `/large-upload.php?t=…` | GET/PUT/POST/DELETE, signed capability | Status, parts, completion, cancellation. |
| `/repository-download.php?t=…` | GET/HEAD, signed reference | Exact project object or Git fast-import export. |
| `/vault-archive.php` | POST, owner + CSRF | Files ZIP/TAR. |
| `/repository-archive.php` | POST, owner + CSRF | Project commit or exact workspace ZIP/TAR. |
| `/audit-download.php` | GET, owner | Filtered activity CSV. |
| `/oauth.php` | Action-specific GET/POST, native hosting | OAuth actions. |
| `/.well-known/oauth-authorization-server` | GET, native hosting | Authorization-server metadata. |
| `/.well-known/oauth-protected-resource` | GET, native hosting | Resource metadata. |
| `/.well-known/oauth-protected-resource/mcp.php` | GET, native hosting | Path-scoped MCP resource metadata. |
| `/manifest.json`, `/sw.js`, `/assets/*` | Public assets | Browser shell, icons, CSS, JavaScript. |
| `/healthz` | GET/HEAD, optional host allowlist | Readiness/service/PID; not data-integrity proof. |

## 9. Upload, download and recovery

### 9.1 Chunk upload

1. Read capabilities and start with destination, name, size, MIME and optional directory-relative path.
2. Receive chunks-v1 protocol, artifact_id, temporary upload_url, limits, expiry and acknowledged parts.
3. GET the URL for status and part number/size/SHA-256.
4. PUT raw bytes to the URL with part=N, exact Content-Length and X-Chunk-SHA256. Numbering starts at zero.
5. Normal parts are 4 MiB; the final part has the exact remainder.
6. Identical retries succeed; conflicting retries fail.
7. The browser hashes bounded slices, validates previously acknowledged hashes before skipping them and keeps unfinished capability metadata in the current tab's sessionStorage.
8. A lost start response can recover the same open upload only for the same current actor/credential, destination, size and MIME. Conflicting declarations/actors cannot take it over.
9. POST the capability URL with action=complete and optional full sha256, or use files_upload_finalize.
10. Verify all parts/full digest and atomically publish one file. Partial uploads are not finished files.
11. Repeated successful chunk completion returns the same receipt. Reconcile an unknown result through status.
12. DELETE cancels an unfinished upload; it does not delete a published file.
13. Expiry/cancellation releases reservations and eligible temporary bytes. Cleanup runs through application paths and the trusted tools/maintain.php CLI. Configure the platform scheduler independently of customer traffic; no scheduler is installed automatically.
14. Accepted legacy staged bodies count toward quota. Legacy publication transfers the charge atomically; hash/quota failure preserves the unexpired body for retry. Consumed legacy URLs remain single-use.

### 9.2 Download

- Native PHP streams private large parts with a read lock; the optional host uses the authorized descriptor/lease bridge.
- Inert attachment MIME, nosniff, sandbox policy and private/no-store caching apply.
- HEAD returns length without the file body.
- One closed, open-ended or suffix byte range is supported. Invalid/multiple ranges produce HTTP 416.
- In the common file helper, If-Range causes a full-response fallback; do not assume validator-based range continuation.
- Agent capabilities recheck current credential, account activation, assigned scope and read permission.
- Project links identify exact authorized content/version and expire.
- Copy can retain shared immutable bytes; deleting the final reference allows collection once no active lease requires them.

## 10. Authentication and OAuth

| Function | Behavior | Limit/dependency |
| --- | --- | --- |
| Password + TOTP | Separate customer/operator flows; six-digit TOTP, 30-second step, current and adjacent windows. | Authenticator, clock and encrypted secret. |
| Pending MFA | Password-to-code flow expires. | 300 seconds. |
| Owner session | Strict cookie session, identity renewal, HttpOnly, SameSite=Lax, secure in standard HTTPS mode. | Standard cookie __Host-BUBU_DATA; private test profiles are separate configuration. |
| Session lifetime | Clear/renew session state on absolute/idle limit. | 12 hours absolute, 30 minutes idle. |
| CSRF | Required for state-changing browser forms/API. | Matching session token. |
| Agent credential | Dedicated token, folder scope, file flags, optional project-creation flag and explicit project grants. | Current active account and current grants. |
| OAuth metadata | Issuer/resource/discovery/authorize/token/register/revoke/JWKS. | Native web routing; absent from restricted Node host. |
| Dynamic registration | Registered HTTPS redirect URIs, none or client_secret_post authentication. | Exact URI validation. |
| Authorization | Code flow, S256 PKCE, resource binding, allowed scopes, owner login and consent. | Current session/agent authorization. |
| Login transactions | Separate transaction state for concurrent connection/login flows. | Session-bound transaction and expiry. |
| Authorization code | Hashed, single-use, client/redirect/PKCE/resource bound. | 300 seconds. |
| Access token | Opaque Bearer token bound to agent/customer/resource. | One hour. |
| Refresh | Rotation, reuse handling and family revocation; offline_access needed. | Up to 30 days; existing family expiry retained. |
| Revocation | Current token/agent/account state checked; refresh does not recreate a removed agent. | OAuth and agent records. |
| Scopes | files:read, files:write, mcp, offline_access. | Constrain underlying rights; no arbitrary project grant. |
| JWKS | Empty key set for opaque-token operation. | Access tokens are not JWTs. |
| Persistent budgets | Explicit rate-limit responses. | Login 10/IP/action/300 s plus 30/account/action/300 s; MCP 120/agent/60 s. |

Native OAuth actions: authorize GET, consent POST, token POST, register POST, revoke POST, metadata GET, jwks GET. Supported grants are authorization_code and refresh_token; response type is code.

## 11. Limits and defaults

**Binary units:** 1 MiB = 1,048,576 bytes; 1 GiB = 1,073,741,824 bytes. Aggregate account allowance and per-operation limits are distinct.

| Area | Limit/default | Interpretation |
| --- | --- | --- |
| Chunked Vault file | 5 GiB / 5,368,709,120 bytes | 64-bit server, quota and physical capacity required. |
| Part | 4 MiB / 4,194,304 bytes | Exact final remainder and per-part SHA-256. |
| Upload request budgets | Per customer per 60 s: PUT 512, status 240, cancel 60, open completion 12 | Completion also limits expensive attempts to 3/upload/60 s; HTTP 429 with Retry-After: 60. |
| Chunk session | 24 hours | Current rights/activation still apply. |
| Open chunk uploads | 8/customer | Shared reservation/quota checks. |
| Legacy signed PUT session | 15 minutes | Small-file staging/finalize route. |
| Multipart/Base64/URL upload | MAX_FILE_SIZE; template 5 MiB | Separate from chunk maximum. |
| Project object | MAX_FILE_SIZE; template 5 MiB | Larger Vault import rejected. |
| Text editor/read preview | 1 MiB | Valid UTF-8. |
| MCP files_read_text/repo_read_file | 1 MiB | files_write_text instead uses the small-file limit. |
| Image preview | 5 MiB | Safe image MIME allowlist. |
| ZIP/TAR snapshot | 512 MiB selected source bytes; entry/selection bound 2,000 | Disk-backed; Vault object inlining still has small-file bound. |
| Git export | 100 MiB budget for unique reachable objects plus accumulated manifests | Additional 16 MiB manifest/message budget; up to 10,000 reachable commits. |
| Projects | 100/customer | Creation bound. |
| Project tree | 2,000 files | Tree bound. |
| Commits | 10,000/project | Retained history included. |
| Workspaces | 20/actor/project | Private identity-owned state. |
| Change requests | 1,000/project | List returns latest 200. |
| Reviews | 200/request | Head/eligibility checks still apply. |
| Stage operations | 1–100/request | Atomic changes array. |
| Log page | Default 50, maximum 200; offset <=100,000 | Additional graph bounds apply. |
| Independent approvals | 0–5 | Configurable review policy. |
| Regular agent creation | MAX_AGENTS; template 5 | Configured account count check. |
| Default account quota | Template 5 GiB | Operator/private installation may differ. |
| Activity CSV | 10,000 matching rows | Use action/date filters. |
| Operator history UI | Latest 50 actions | Records remain stored per local policy. |
| MCP body | Default 8 MiB | Computed maximum of 8 MiB and Base64 budget plus 1 MiB. |
| PHP-FPM example | Upload 5M, POST 8M, memory 256M, execution/input 120 s | Host must apply .user.ini/equivalent. |
| Completion hashing | Up to 300 s requested | Server/proxy timeout must permit it. |
| Optional host body | 8 MiB; 4 simultaneous buffered body requests | Busy/oversized rejection. |
| Optional host downloads | 4 concurrent large-object GET streams | 64 KiB buffers/backpressure. |
| Optional host PHP | Memory 128M, upload 5M, POST 8M, execution 30 s | Completion raises its own time allowance. |
| Host lease | Refresh 30 s; stale 120 s | Independent worker; release/cleanup. |
| PNG/MP4/TXT adapter | Exactly three nonempty files, each <=5 MiB; encoded changes <=7 MiB | Project workflow, not large Vault transfer. |
| Separate Media Exchange | Configured by the separate installation | Its transfer/storage limits are independent of DATA; DATA 5 GiB support does not raise them. |

Quota includes logical Vault sizes, project history/staging as accounted by the repository service, accepted legacy temporary bodies and active chunk reservations. Physical sharing does not remove a copy's logical charge. Finalization transfers charges without double counting; failed publication does not expose a partial finished file.

## 12. Optional host and automatic operation

1. Requires an existing configured database/private profile; does not provision accounts or silently create a fresh instance.
2. Serializes PHP/WASM requests and allows explicit peers, Host values, application routes and static assets.
3. Provides LAN HTTPS and a loopback-only HTTP listener. Standard PHP still enforces HTTPS; a custom local UI profile is a separate private setting.
4. Forwards only the four documented BUBU_DATA environment names into PHP. Client headers cannot supply secrets or activate internal streaming.
5. PHP authenticates/scopes/ranges a large download. Node validates and consumes the private descriptor, never exposing it to clients.
6. Streaming uses backpressure, validated object identifiers/containment, symlink rejection and an independent lease-heartbeat worker.
7. Finish/abort releases the exact lease and queues eligible collection. Crashed leases expire; cleanup still needs its application path to run.
8. Checks TLS certificate replacement every ten seconds.
9. SIGTERM drains queued work and requests WAL checkpoint.
10. The current-user macOS LaunchAgent template supplies RunAtLoad/KeepAlive after login. It does not install a pre-login daemon, start Brain or replay adapter mutations.
11. Native hosting uses its own web-server/platform service manager.
12. Cross-device automatic synchronization belongs to separate Brain/Media Exchange services, not a daemon installed by DATA source.

## 13. Optional Brain adapter and device transfer

### Prepared adapter job

The supplied adapter/showcase.py:

1. Reads an explicit private plan and a persistent locked/atomically saved journal.
2. Validates source root, relative paths and exactly one PNG, MP4 and UTF-8 TXT.
3. Checks implemented file signatures, expected sizes and SHA-256.
4. Looks up the actual original Brain record/hash/coordinates; a mirror is not a new original.
5. Confirms DATA project visibility and prepared workspace/version/head.
6. Stages bounded objects and commits against expected state.
7. Verifies committed remote sizes/hashes.
8. Writes a metadata-only Brain version event with an idempotency key.
9. Looks that event up and compares its full content before declaring LINKED.

States include PREPARED, STAGED, COMMIT_RESULT_UNKNOWN, LINK_PENDING and LINKED. Unknown commit acknowledgement is reconciled by marker/parent/producer. Lost staging acknowledgement can remain an explicit workspace conflict.

The event begins with technical review pending and publication not approved. These are stored workflow metadata; the adapter does not review, merge or publish. It creates no accounts, repositories, scheduler or public posts. Dependencies are Python, prepared DATA identities/project/workspace, original Brain source, private plan/files/journal, protected credentials and trusted endpoints. Connections allow HTTPS or loopback HTTP and reject redirects.

### Separate Media Exchange

- Publishes explicit artifacts, transfers them automatically between configured peers and records byte-count/SHA-256 receiver receipts.
- Receiver receipt proves file delivery, not agent review or source integration.
- Service source/configuration, peer trust, quotas and artifact rules are outside this DATA repository.
- No bundled automatic mapping copies every DATA change into an exchange publication.
- No active SQLite/WAL replication between separate DATA writers is provided.

## 14. Operation and failure semantics

| Condition | Behavior / requirement |
| --- | --- |
| Startup/restart | Reuse the same configuration, secret, data/object paths and compatible crypto backend. Process readiness is distinct from data retention. |
| Source update | Preserve private state; apply schema migration on database access. |
| Consistent retention/restore | SQLite and referenced object directories must remain consistent; include keys/config and relevant external artifacts/journals. Git export is not a service backup. |
| Denied rights/suspension | Deny; do not automatically obtain broader credentials. |
| Stale workspace/head/review | Explicit conflict; reload/reconcile against current state. |
| Unknown mutation result | Inspect state/receipt before retry; do not blindly duplicate. |
| Chunk/hash failure | Leave unpublished, report failure; valid acknowledged parts can be retried/resumed. |
| Legacy finalize hash/quota failure | Retain unexpired accepted body for retry; consumed URL remains single-use. |
| Expiry | Obtain new authorized capability/session as needed. |
| Scheduled maintenance | Native PHP CLI tools/maintain.php with a bounded batch; expired uploads and durable deleted-account cleanup. Configure scheduler, disk monitoring and alerts separately. |
| Last object reference | Collect when no live reference/read lease requires bytes. |
| Disk/timeout | Provide capacity for parts, SQLite journals, archives and hashing duration. Declared maximum alone does not provide disk space. |
| Git portability | Import fast-import into a separate Git repository; BUBU IDs and resulting Git IDs differ. |
| Public artifacts | Keep secrets, live configuration, token-bearing URLs and private records out of source/screenshots/evidence. |

## 15. Explicitly absent or separate functions

1. Git clone/fetch/push, reverse Git import, GitHub publication automation.
2. Automatic line-by-line merge.
3. Automatic Vault-to-project synchronization.
4. Active-active DATA replication/database merging.
5. Brain memory editing/admin/device-sync controls in DATA UI.
6. Bundled adapter scheduler or automatic mutation replay.
7. 5 GiB project objects, Base64 bodies, text editor or unbounded bulk archives.
8. Automatic expansion of companion Media Exchange limits.
9. OAuth discovery/authorization in restricted Node host.
10. MCP SSE, durable sessions, resource/prompt catalogs or JSON-RPC batches.
11. End-to-end encryption against operator or complete Vault/database encryption.
12. Stored-code execution, CI/build execution, image/video generation, transcoding, malware scanning, public social posting or YouTube/X uploading.
13. Subscription billing, automatic email delivery or emailed self-service password recovery.
14. Offline authenticated data/API storage through service worker.
15. Pre-login system service installed by current-user LaunchAgent.

## 16. Source reference list

Repository-relative references:

- Overview/dependencies: README.md, docs/INSTALLATION.md, private/config.example.php, .env.example, bubu-data/.user.ini, bubu-data/.htaccess.
- File/folder implementation: bubu-data/lib/vault.php, bubu-data/lib/file-management.php, bubu-data/api.php.
- Large transfer/storage: bubu-data/lib/large-uploads.php, bubu-data/lib/file-objects.php, bubu-data/lib/file-response.php, bubu-data/large-upload.php, docs/LARGE-FILES.md.
- MCP contracts: bubu-data/lib/mcp.php, bubu-data/lib/repository-tools.php.
- Projects: bubu-data/lib/repository.php, bubu-data/lib/repository-schema.php, bubu-data/lib/repository-storage.php, bubu-data/lib/repository-crypto.php, docs/REPOSITORIES.md.
- Auth/security: bubu-data/lib/auth.php, bubu-data/lib/security.php, bubu-data/lib/totp.php, bubu-data/lib/crypto.php, bubu-data/lib/credentials.php, bubu-data/lib/http-security.php, SECURITY.md.
- OAuth: bubu-data/oauth.php, bubu-data/lib/oauth-core.php, bubu-data/lib/oauth-login.php, bubu-data/lib/oauth-metadata.php, bubu-data/.well-known/.
- Operator/activity: bubu-data/lib/operator.php, bubu-data/lib/audit.php, bubu-data/admin.php, bubu-data/audit-download.php.
- UI/cache: bubu-data/dashboard.php, bubu-data/lib/*-ui.php, bubu-data/assets/, bubu-data/manifest.json, bubu-data/sw.js.
- Optional host: runtime/README.md, runtime/package.json, runtime/server.mjs, runtime/stream-object.mjs, runtime/lease-heartbeat.mjs, runtime/bubu-data.plist.example.
- Adapter: adapter/README.md, adapter/showcase.py, adapter/test_showcase.py.
- Operation/MCP/tests: docs/OPERATIONS.md, docs/MCP-QUICKSTART.md, docs/TESTING.md, tests/package.json, tools/check_mcp.py, tools/maintain.php.
- Licenses: THIRD-PARTY-NOTICES.md, LICENSE, `runtime/package-lock.json` and `tests/package-lock.json`.
