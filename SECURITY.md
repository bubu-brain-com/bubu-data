# Security

## Supported scope

Security reports are welcome for the current BUBU DATA application, its MCP interface, authentication, permissions and optional local host. Include the affected version, deployment mode and a minimal reproduction with synthetic data.

## Deployment boundaries

Serve only `bubu-data/`. Keep private configuration, SQLite data, sessions, TLS keys, logs and backups outside the web document root. Restrict their access to the service account and administrator. Use HTTPS with valid certificates and keep secure cookies enabled.

The example configuration reads named environment settings. A `.env` file is not loaded automatically. Never commit real configuration, credentials or runtime data. Git ignore rules do not remove secrets already stored in history and are not an authorization boundary for MCP file tools.

Small Vault files and legacy temporary uploads are ordinary SQLite bytes. Larger Vault files use private immutable filesystem chunks outside the web root; they are not encrypted at rest by the application. Project objects and authenticator secrets use server-side authenticated encryption. Server operators can access data and encryption keys. Keep APP_SECRET and the selected crypto backend stable when moving or restoring data.

Agents have separate file permissions and explicit project grants. Project read access includes the entire project history, including files deleted from a later version. Keep confidential projects separate. Independent merge approval requires an explicit approval count; branch protection alone does not require another reviewer.

Treat signed upload and download URLs as temporary credentials. Do not log, publish, commit or copy their tokens into evidence. A browser may retain an unfinished upload capability in its current tab's session storage for explicit resume; clear it after completion or cancellation. Keep agent credentials in the client or protected service environment.

The optional Node/PHP-WASM host is limited to explicitly allowed LAN peers. It serializes requests, enforces Host and route restrictions, and has bounded request sizes. Native web hosting is required for OAuth. The local host is intended for private use; Internet deployment requires an appropriate web server and deployment review.

## Testing and reporting

Use a disposable installation and synthetic data for active tests. Agree on scope before testing a running service. Check the exact source and dependency versions; a dependency audit alone does not establish application security. See [testing](docs/TESTING.md).

If GitHub private vulnerability reporting is enabled, use the repository’s **Security → Report a vulnerability** option. Otherwise contact a repository maintainer privately to agree on a reporting channel. Keep credentials, personal data and exploit details out of public issues until coordinated disclosure.
