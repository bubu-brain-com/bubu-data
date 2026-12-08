# Optional local macOS host

This optional host runs a configured DATA workspace on a private local network. Native PHP hosting remains supported and does not require this Node host. This helper serializes PHP 8.3/WASM requests and is intended for a trusted, explicitly allowed LAN peer pair, not unrestricted Internet traffic or production load. It exposes the DATA browser interface and MCP endpoint.

Use the repository layout: `runtime/server.mjs`, sibling `bubu-data/`, and sibling `private/`. Node >=24.18 and npm >=11.16 are required. From `runtime/` run `npm ci`; the included lockfile pins PHP-WASM 3.1.58. Prepare the private configuration and initialize an empty database with the PHP application before starting this optional host. The helper requires that configured database and does not initialize it itself.

The root package manifest overrides PHP-WASM's `ws` dependency to 8.23.0, the upstream fix for [GHSA-37g9-w4hg-h9qr](https://github.com/websockets/ws/security/advisories/GHSA-37g9-w4hg-h9qr). Keep that manifest and its lockfile together; do not copy the older upstream dependency lock over this one. This narrowly scoped override does not change the PHP application or install a WebSocket listener in the host.

Copy `host.example.json` to `../private/host.json`. Replace the documentation-only IP addresses with the exact local interface and permitted peers; set absolute paths to the private TLS key and certificate. Use a valid certificate and trusted local issuer. Keep private directories owner-only, configuration and keys private, and logs outside the document root.

The PHP configuration must match the host: APP_DOMAIN is the hostname/IP without a port; APP_URL must include the actual HTTPS port when nonstandard. Keep FORCE_SSL enabled and use the LAN HTTPS UI. The host also opens a loopback-only HTTP listener for local integration/health; with the standard SSL-only PHP configuration, page requests there redirect to APP_URL. Do not disable secure cookies or HTTPS merely to use the loopback UI. A pre-existing custom local-UI profile is a separate private deployment concern.

For the env-backed PHP template, inject the four `BUBU_DATA_*` values from `.env.example` into the Node service process. The host forwards only those explicit settings using PHP's public constant-definition API. Client headers cannot supply them. A private environment file or a private LaunchAgent EnvironmentVariables configuration must be owner-readable only and must not be committed. Existing literal private PHP profiles keep their current behavior.

The selected application routes include signed PUT and resumable chunk uploads, ZIP/TAR archive and CSV activity downloads. Other PUT routes are rejected. The helper limits request bodies to 8 MiB and retains 5M/8M PHP upload/POST defaults and 128M memory. Large Vault files use bounded 4 MiB parts up to 5 GiB; they do not require a multi-gigabyte request or response buffer. Completion hashes incrementally and can take up to 300 seconds. Range and HEAD response headers are forwarded. The trusted host consumes an internal, authorized descriptor to stream private object parts with backpressure; the descriptor is never sent to the client. See [large files](../docs/LARGE-FILES.md). Only selected application routes and static assets are forwarded. OAuth discovery/authorization routes are not exposed by this restricted helper; use a properly configured native web deployment for that use case. `/healthz` reports process readiness and PID to allowed peers. A successful health response does not itself verify stored data.

Start with an absolute Node path and absolute `runtime/server.mjs` path. Stop with SIGTERM; the host drains queued requests and requests a WAL checkpoint. TLS certificate replacement is checked every ten seconds. Keep the same source, configuration, crypto backend and database paths on restart.

## Login startup

Edit `bubu-data.plist.example`, replacing all `/absolute/path/...` values with your private installation and Node executable. Copy it to `~/Library/LaunchAgents/local.bubu.data.plist`. Create the private log directory first. The label is `local.bubu.data`; the owner may choose a different consistent label. The template runs as the current user, not root, after login, with KeepAlive and a restrictive umask.

```sh
launchctl bootstrap "gui/$(id -u)" "$HOME/Library/LaunchAgents/local.bubu.data.plist"
launchctl print "gui/$(id -u)/local.bubu.data"
launchctl kickstart -k "gui/$(id -u)/local.bubu.data"
```

Stop and disable startup with:

```sh
launchctl bootout "gui/$(id -u)" "$HOME/Library/LaunchAgents/local.bubu.data.plist"
```

After a process restart check the same repository head, file hashes, grants and review policy through the authenticated interface. A LaunchAgent starts after login, not while the user is logged out.

Large-object downloads are limited to four concurrent streams. Each uses a standard Node worker to refresh the validated read lease every 30 seconds, including while PHP/WASM occupies the main thread. The worker stops before its lease file descriptor closes; completed or aborted streams release the exact lease inode and queue private-object collection. Buffered request bodies are separately limited to four simultaneous requests of at most 8 MiB each. These limits bound resource use; rejected busy requests return an explicit status for retry.
