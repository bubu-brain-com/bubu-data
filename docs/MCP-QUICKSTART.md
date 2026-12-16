# Standalone MCP quick start

BUBU DATA is a standalone MCP server. Its own customer account, agent credential, SQLite database and web UI are sufficient. BUBU Brain, a Brain account/license and the optional Python adapter are not prerequisites.

Install the PHP application using `INSTALLATION.md`. Keep the private profile outside the web root. Open the DATA admin/customer interface to complete activation and two-factor setup, create a scoped agent, and explicitly grant its repository rights.

In a compatible MCP client, add your own `https://YOUR-HOST/mcp.php` endpoint using Streamable HTTP. Use the client's OAuth flow on a native deployment that exposes the OAuth routes, or its protected Bearer credential configuration. A client-specific JSON schema is not a universal MCP configuration format; use that client's server settings. Never put a real token in a committed example or a chat message.

Connect, inspect `initialize` and `tools/list`, and call `files_list` or `repo_list` with the assigned agent. Empty lists can be correct for a new account. Create a test folder/repository through the DATA UI and explicitly grant access before testing writes. Do not solve a denied operation by giving an agent operator credentials.

The optional restricted LAN host uses the same DATA endpoint with an authorized Bearer token. It does not expose the native OAuth discovery/authorization routes; see `../runtime/README.md`.

## Client configuration examples

### Cursor

Merge the following into your user configuration at `~/.cursor/mcp.json` (`%USERPROFILE%\.cursor\mcp.json` on Windows). Keep any existing server entries. Replace `YOUR-HOST` with your installation's hostname and optional HTTPS port.

On a native PHP deployment with OAuth discovery enabled:

```json
{
  "mcpServers": {
    "bubu-data": {
      "url": "https://YOUR-HOST/mcp.php"
    }
  }
}
```

Connect through the client's OAuth sign-in. The PHP deployment must expose the supplied OAuth discovery and authorization routes.

For Bearer authentication, use this alternative:

```json
{
  "mcpServers": {
    "bubu-data": {
      "url": "https://YOUR-HOST/mcp.php",
      "headers": {
        "Authorization": "Bearer ${env:BUBU_DATA_TOKEN}"
      }
    }
  }
}
```

Set `BUBU_DATA_TOKEN` privately in the environment inherited by the client to the scoped agent token generated under **Agents**. Restart the client after changing its environment. Do not replace the variable reference with a real token in shared JSON. Remote server entries do not support Cursor's `envFile`; use the inherited environment or OAuth.

See the [Cursor MCP configuration reference](https://cursor.com/docs/context/mcp) for configuration locations, remote headers and environment interpolation.

### Claude Desktop

Remote MCP servers use **Customize → Connectors → Add custom connector**. Enter `https://YOUR-HOST/mcp.php`, select **OAuth** (automatic registration/DCR when offered) or **API key → Authorization: Bearer**, and complete the connection. In the Bearer setting, paste only the agent token; Claude adds the prefix.

The remote connector connects from Anthropic's cloud, so the endpoint must be publicly reachable over HTTPS on port 443. A private LAN server is not reachable through that connector. The optional restricted local host also does not expose OAuth; use a local MCP client with Bearer support for that deployment.

`claude_desktop_config.json` configures local command-based servers. The Cursor `url`/`headers` examples above are not a Claude Desktop JSON schema. The remote connector needs no local bridge package. See [Claude's remote connector guide](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp).

### Verify the connection

After connecting, inspect `initialize` and `tools/list`; this source exposes 49 tools. Start with `files_list` or `repo_list`. A newly created agent can correctly see an empty list until its folder contains files or it receives explicit project grants. Use a disposable project for any write test.

For files larger than 5 MiB, use files_upload_session and its chunks-v1 response: upload bounded 4 MiB parts with SHA-256, inspect status when resuming, then call files_upload_finalize. The maximum is 5 GiB. Never send a complete multi-gigabyte file as Base64 or one HTTP body. See [the resumable protocol](LARGE-FILES.md). files_read returns the usual scoped signed download URL; inline text and repository-object limits are separate.

Choose a transfer method using both the file size and the connected service's returned schema. A client may adopt a lower inline-transfer threshold (for example 1 MiB) to protect its context budget; that is a client policy, not the server's 5 MiB inline-upload limit. For a signed upload, select the single-PUT or `chunks-v1` protocol actually returned by `files_upload_session`. Do not send a complete large file to a chunked session. Treat signed transfer URLs as temporary credentials and do not paste them into public logs or messages. A network failure after transfer is not proof of failure; inspect the session and receipt before retrying.

## Choose Vault or repository operations

Vault files and versioned repository files are separate stores. A matching path does not keep them synchronized.

| Task | Operations | Result and permission boundary |
| --- | --- | --- |
| Browse or edit ordinary files | `folders_*`, `files_list`, `files_stat`, `files_read_text`, `files_write_text`, `files_move`, `files_delete` | Paths are relative to the agent's assigned Vault folder. Each operation checks its Vault rights. Replacing an existing file needs explicit overwrite and delete permission; `expected_hash` protects text replacements against stale reads. |
| Transfer file bytes | `files_upload`, `files_upload_url`, `files_upload_session`, `files_upload_finalize`, `files_read` | Inline Base64, public HTTPS import, or signed transfer URLs. Signed URLs require the installation's HTTP file routes; a URL response alone does not transfer bytes. |
| Browse immutable history | `repo_list`, `repo_branches`, `repo_files`, `repo_read_file`, `repo_log`, `repo_diff` | Use native repository IDs and explicit repository grants. For revision reads, select at most one workspace, commit or branch; omission selects main. These are not GitHub operations. |
| Stage and commit a change | `repo_checkout`, `repo_status`, `repo_apply_changes`, `repo_commit` | A workspace belongs to its creating identity. Stage with the exact workspace version; commit with that version and the current branch head. Protected branches reject direct commits. |
| Review and merge | `repo_request_create`, `repo_request_get`, `repo_review`, `repo_merge_preview`, `repo_merge` | Reviews refer to exact pinned heads. The author's approval does not count toward required independent approvals. Previewing a merge does not approve it. |
| Copy Vault files into history | `repo_import_vault` | Explicitly copies the scoped Vault files into an own workspace. Existing destination paths reject the import. Commit separately; later Vault edits do not update history automatically. |

`repo_grants`, `repo_grant` and `repo_delete` describe shared owner-API operations. They remain unavailable to MCP agent tokens, even if an agent has repository manage permission. The account owner uses the browser or owner API for those actions. Other repository rights do not follow automatically from Vault read/write access.

Use the live `tools/list` catalogue for every operation's parameters, limits, alternatives and returned fields. All tools include `outputSchema` and behavior annotations. Successful calls return the same JSON object in `structuredContent` and in the existing JSON text content; clients may keep reading either representation. Tool failures use `isError=true` and do not claim a successful structured result. Authentication, invalid JSON-RPC requests and transport errors may fail before tool execution.

Annotations are descriptive hints for clients, not permissions or approval decisions. The server still enforces access control, quotas, branch protection and review policy. `readOnlyHint` identifies reads; `destructiveHint` marks operations that can replace, remove or change existing state. Write operations conservatively advertise no idempotency guarantee. Only `files_upload_url` contacts an external resource during the tool call.

After a conflict, read fresh status before deciding how to reconcile. After an interrupted write, inspect the resulting workspace, branch or upload before retrying: loss of an acknowledgement does not prove that the write failed. The optional [stdio test instance](GLAMA.md) has disposable state and is separate from a persistent HTTPS installation.

## Optional BUBU Brain integration

To link a prepared PNG/MP4/text change to an original Brain record, use the separate `../adapter/` workflow. Its credentials come from named environment variables and its real plan/journal stay private. It writes one verified DATA commit and one Brain receipt; review/merge remains separate. It does not start with the DATA server or make Brain a dependency of DATA. The exact plan fields and retry behavior are documented in `../adapter/README.md` and demonstrated with synthetic values in `../adapter/test_showcase.py`.
