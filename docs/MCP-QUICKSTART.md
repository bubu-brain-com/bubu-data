# Standalone MCP quick start

BUBU DATA is a standalone MCP server. Its own customer account, agent credential, SQLite database and web UI are sufficient. BUBU Brain, a Brain account/license and the optional Python adapter are not prerequisites.

Install the PHP application using `INSTALLATION.md`. Keep the private profile outside the web root. Open the DATA admin/customer interface to complete activation and two-factor setup, create a scoped agent, and explicitly grant its repository rights.

In a compatible MCP client, add your own `https://YOUR-HOST/mcp.php` endpoint using Streamable HTTP. Use the client's OAuth flow on a native deployment that exposes the OAuth routes, or its protected Bearer credential configuration. A client-specific JSON schema is not a universal MCP configuration format; use that client's server settings. Never put a real token in a committed example or a chat message.

Connect, inspect `initialize` and `tools/list`, and call `files_list` or `repo_list` with the assigned agent. Empty lists can be correct for a new account. Create a test folder/repository through the DATA UI and explicitly grant access before testing writes. Do not solve a denied operation by giving an agent operator credentials.

The optional restricted LAN host uses the same DATA endpoint with an authorized Bearer token. It does not expose the native OAuth discovery/authorization routes; see `../runtime/README.md`.

For files larger than 5 MiB, use files_upload_session and its chunks-v1 response: upload bounded 4 MiB parts with SHA-256, inspect status when resuming, then call files_upload_finalize. The maximum is 5 GiB. Never send a complete multi-gigabyte file as Base64 or one HTTP body. See [the resumable protocol](LARGE-FILES.md). files_read returns the usual scoped signed download URL; inline text and repository-object limits are separate.

## Optional BUBU Brain integration

To link a prepared PNG/MP4/text change to an original Brain record, use the separate `../adapter/` workflow. Its credentials come from named environment variables and its real plan/journal stay private. It writes one verified DATA commit and one Brain receipt; review/merge remains separate. It does not start with the DATA server or make Brain a dependency of DATA. The exact plan fields and retry behavior are documented in `../adapter/README.md` and demonstrated with synthetic values in `../adapter/test_showcase.py`.
