# Installation

Configure the storage-maintenance command with the existing service scheduler every five minutes after installing the application. This is required to expire abandoned uploads independently of customer activity. See [maintenance and disk monitoring](OPERATIONS.md); the source provides `tools/maintain.php` but does not install a system task automatically.

## PHP application

Use a PHP 8.3 environment with PDO SQLite, OpenSSL, fileinfo and mbstring available. Sodium is preferred when available. Preserve the same crypto backend when moving or restoring development data: the current implementation selects Sodium or its OpenSSL fallback according to runtime availability. The included automated runtime checks use PHP 8.3/WASM; verify the intended native web server separately. The application uses SQLite for metadata and small file bodies, and private filesystem objects for large file bodies; no separate database server is required.

For `files_upload_url`, also enable PHP cURL. The implementation uses it to pin the validated destination address; it does not fall back to an unpinned URL fetch when cURL is absent.

Keep `private/` and `bubu-data/` as sibling directories. Configure the web server's document root to `bubu-data/` only. Never serve the repository root or `private/`. The private `.htaccess` is defense in depth for Apache, not a substitute for the correct document root.

Copy `private/config.example.php` to `private/config.php`. Set your hostname, a fresh 64-character hexadecimal APP_SECRET and a password hash for the operator. Generate a secret locally with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Generate the operator password hash in a trusted local password-hashing tool using PHP's `password_hash`; never put a real password in documentation, command history or a committed file. Keep DEBUG disabled and FORCE_SSL enabled.

The recommended template reads `BUBU_DATA_DOMAIN`, optional `BUBU_DATA_URL`, `BUBU_DATA_APP_SECRET` and `BUBU_DATA_ADMIN_PASSWORD_HASH` from the service environment. `.env.example` contains placeholders only. Store actual values in the hosting/service manager's private environment configuration, outside the web root and source checkout, and restrict file access to the service owner. A file named `.env` is not loaded or executed automatically: the service manager must inject the variables. For PHP-FPM, configure the permitted variables for that application's pool; do not assume the shell's environment reaches PHP. The optional Node host forwards only these four names into its PHP runtime. Missing/invalid secrets or an HTTP, mismatched-host or credential-bearing APP_URL stop startup.

The URL must name this installation's HTTPS origin, with its port when nonstandard. Keep the installation-specific profile private and retain its key while retaining encrypted development data.

Small Vault files and legacy temporary uploads are unencrypted SQLite bytes. Larger Vault files and resumable chunks are unencrypted private filesystem objects under private/data/, outside the web document root. Project file objects and authenticator secrets use server-side authenticated encryption; this is not end-to-end encryption against the operator. Keep the database, object directories and APP_SECRET private. Project objects carry a crypto-format marker; authenticator secrets depend on the selected runtime crypto backend, so preserve that backend when retaining development data. See [security](../SECURITY.md).

Create `private/data/` if needed. Grant the PHP service account write access to that directory, including SQLite journal files; restrict the configuration to the service account and administrator. Keep the APP_SECRET stable: replacing it without migrating encrypted data makes existing objects unreadable.

Use valid HTTPS. The example detects direct HTTPS through the server HTTPS variable and does not trust incoming forwarded headers. A reverse proxy must terminate TLS and provide a deliberately configured trusted HTTPS environment; do not disable HTTPS enforcement as a public deployment shortcut.

Vault files can be up to 5 GiB (5,368,709,120 bytes) on a 64-bit PHP runtime through the resumable chunk protocol. Ordinary multipart, inline/Base64 uploads and project objects retain their separate 5 MiB limit. Each large-file request carries at most 4 MiB; a multi-gigabyte request body is unnecessary. The supplied `.user.ini` sets a 5M upload limit, 8M POST limit, 256M memory and 120-second execution/input limits for PHP-FPM. Confirm that the host applies them; other PHP SAPIs may use different configuration. Base64 requests need additional room. The optional WASM host has its own 8 MiB request, 128M memory and 30-second PHP execution bounds. Completion hashing allows up to 300 seconds; configure the server or trusted host timeout accordingly without enlarging ordinary request buffers. See [large files](LARGE-FILES.md). Increase other limits together only after testing the intended server. The application initializes its schema when the configured database is opened; use a separate empty database for a fresh test installation.

## Accounts and agents

Open `/admin.php` to manage customer accounts with the configured operator password and TOTP. Open `/` for the customer login and `/dashboard.php` for files, agents and repositories. Use the browser interface to create the account, scoped agent tokens and repository grants. Do not share the operator credential with agents.

On a new installation, finish the operator's offered two-factor setup after the first password login. Then create/activate the customer account and complete its separate two-factor setup through the browser interface. Do not use the synthetic test configuration as a live profile.

For two-agent work use distinct producer and reviewer identities. Grant only the needed project rights, protect the target branch and set required approvals explicitly. A suitable producer has read/write/commit/branch; the independent reviewer needs read and, only if intended, merge. Management rights are separate.

Connect an MCP client to `https://YOUR-HOST/mcp.php` with its own credential. Inspect initialize and tools/list from the actual deployment: a connector with a different version may expose a different catalogue. The optional read-only check is `python tools/check_mcp.py https://YOUR-HOST/mcp.php`; it prompts for the token without saving it.

## Optional Brain adapter

Use Python 3.10 or later and the standard library. See `adapter/README.md`. The PHP application itself does not require Python or Brain. A production web server should manage PHP; optional local macOS service details are described in the operation guide when included.

## Source control and updates

The `.gitignore` protects local Git operations; DATA MCP tools do not automatically enforce it. Inspect the explicit path list before `repo_apply_changes` or `repo_import_vault`. An ignore rule does not remove a secret already stored in history. Real configuration, credentials, database/journals, backups and sessions stay outside versioned source.

Keep local configuration and test data separate from source changes. When retaining development data, preserve its `private/config.php`, APP_SECRET, database and crypto backend. See `OPERATIONS.md` for backup and restore.

## Current upload and download routes

Allow the application’s authenticated PHP endpoints, including `upload.php` for signed PUT uploads, `large-upload.php` for resumable part/status/finalize/cancel requests, `vault-archive.php`, `repository-archive.php` and `audit-download.php`. Preserve `Authorization`, `Content-Type`, Range and conditional request headers through any proxy, and preserve response status, content type, length and range headers. Native OAuth also requires `oauth.php` and the supplied `.well-known` discovery routes. On Apache, enable `mod_rewrite` for those extensionless routes; `DirectoryIndex` does not provide equivalent routing.

For native Apache hosting, use Apache 2.4.13 or newer and preserve the `CGIPassAuth On` setting included in `bubu-data/.htaccess`. This passes the existing Bearer `Authorization` header to PHP. Permit the supplied per-directory configuration with `AllowOverride All`, or place its directives in the application's server-side `<Directory>` configuration when `.htaccess` is disabled. See the [Apache CGIPassAuth reference](https://httpd.apache.org/docs/2.4/mod/core.html#cgipassauth). Verify an authenticated MCP `initialize` request on the actual native deployment; a test that injects PHP server variables does not verify Apache header forwarding.

A signed upload has three steps: `files_upload_session`, HTTP PUT to the returned URL, then `files_upload_finalize`. The configured file-size limit and permissions apply at each stage. The upload is not a Vault file until finalization succeeds. Keep temporary upload records private along with the main database.

File downloads support HEAD and a single byte range. Test the actual server path before relying on video seeking or resumable clients. Archive downloads are prepared before transfer, preserve stored bytes and remain subject to archive limits.
