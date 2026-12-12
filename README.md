# BUBU DATA
[![Repository checks](https://github.com/bubu-brain-com/bubu-data/actions/workflows/checks.yml/badge.svg)](https://github.com/bubu-brain-com/bubu-data/actions/workflows/checks.yml)

[![RepoRanker](https://reporanker.com/badge/bubu-brain-com/bubu-data)](https://reporanker.com/repos/bubu-brain-com/bubu-data)

BUBU DATA manages repositories and files for people and multiple AI agents. Each agent can have separate repository permissions and its own workspace. Use the browser interface or MCP to work with branches, versions, reviews and protected merges.

It runs as a PHP/SQLite application with a standalone MCP endpoint.

## Choose a starting point

| Goal | Path | Expected result |
| --- | --- | --- |
| Inspect the available tools | [Glama directory listing](https://glama.ai/mcp/servers/bubu-brain-com/bubu-data) or [disposable stdio container](docs/GLAMA.md) | Inspect a temporary instance without production credentials. |
| Host a persistent workspace | [PHP installation](docs/INSTALLATION.md) and [maintenance](docs/OPERATIONS.md) | Browser access and a private storage directory outside the site root. |
| Connect an agent | [MCP quick start](docs/MCP-QUICKSTART.md) | A scoped client can discover the permitted tools. |
| Associate files with memory | [Optional adapter](adapter/README.md) | A DATA version linked to an existing Brain entry through two MCP connections. |

![BUBU DATA browser UI with Files, Projects, Agents, Settings and Help navigation, scoped folders, and separate coding and review agent permissions](docs/agent-access.jpg)

*Agent access in the browser: folder permissions and explicit project grants. Real application screenshot with synthetic demo data, prepared with AI assistance.*

## What you can do

* Manage repository versions with branches, tags, private workspaces, change requests, reviews and protected merges.
* Set each agent's repository rights separately: read, edit, save versions, manage branches and tags, merge, or manage the repository.
* Scope an agent's file access to an assigned folder and explicit file permissions.
* Upload files and folders, search your collection, edit UTF-8 text, and download selections as ZIP or TAR.
* Connect compatible MCP clients using OAuth or a protected Bearer token.
* Export project history in Git fast-import format and review account activity as CSV.

Files may contain documents, images, audio, video, archives or source code. Stored code is treated as data.

The [Brain adapter](adapter/README.md) is an optional test example for trying the connection between your BUBU DATA and BUBU Brain installations. It saves one PNG image, one MP4 video and one UTF-8 text file as a version in DATA, then records a reference to that version and an existing source entry in Brain. The example's README explains the setup and how to run it. BUBU DATA works without this example and without Brain.

## Command line

Clone the project into a development directory. Review the [deployment layout](docs/INSTALLATION.md) before copying files to a web server.

~~~sh
git clone https://github.com/bubu-brain-com/bubu-data.git
cd bubu-data
~~~

For an isolated trial, use Docker and an MCP stdio client. The process waits for JSON-RPC on standard input. It exposes no browser port and discards the test workspace on exit.

~~~sh
docker build -t bubu-data-mcp .
docker run --rm -i --init --memory=256m --cpus=1 --pids-limit=32 bubu-data-mcp
~~~

## Get started

Use PHP 8.3 with PDO SQLite, OpenSSL, fileinfo and mbstring. Enable cURL for uploads fetched from a URL. Sodium is recommended for repository encryption. The PHP application needs no Node.js runtime or database server.

1. Follow [installation](docs/INSTALLATION.md), with `bubu-data/` as the web document root and `private/` outside it.
2. Open `/admin.php`, complete administrator verification and create an account.
3. Activate the account, set up its authenticator, and create a scoped agent under **Agents**.
4. Add `https://YOUR-HOST/mcp.php` to your MCP client. See the [standalone connection guide](docs/MCP-QUICKSTART.md).

For directory inspection or trying MCP over stdio, an [optional disposable container](docs/GLAMA.md) starts a separate empty test instance. It does not use your existing DATA installation and does not retain data after exit.

The browser workspace has five areas: **Files**, **Projects**, **Agents**, **Settings** and **Help**. Interface text, help and server messages are in English. Your own filenames and content retain their original language.

Schedule [storage maintenance](docs/OPERATIONS.md) every five minutes. It clears expired upload state even when no users are active.

### Verify an existing HTTPS deployment

With Python 3 and a scoped test agent, replace YOUR-HOST with your own DATA host. The [read-only checker](tools/check_mcp.py) prompts for a Bearer token without echoing it. Use a private interactive terminal. Keep credentials out of URLs and shell history.

~~~sh
python tools/check_mcp.py https://YOUR-HOST/mcp.php
~~~

Look for exit code 0 and successful checks for initialization, tool discovery, ping and OAuth metadata. A successful response does not imply write permission. If the checker reports a redirect, use the canonical HTTPS endpoint directly. If discovery works but expected tools are missing, inspect the agent scope and installed version.

### Connect your MCP client

For **Cursor**, merge this into your user-level `~/.cursor/mcp.json` (on Windows: `%USERPROFILE%\.cursor\mcp.json`). Replace `YOUR-HOST` with your own installation. On a native PHP deployment, connect using the client's OAuth sign-in:

```json
{
  "mcpServers": {
    "bubu-data": {
      "url": "https://YOUR-HOST/mcp.php"
    }
  }
}
```

For a **Bearer token**, use this alternative. Set `BUBU_DATA_TOKEN` in the environment inherited by Cursor to the scoped agent token created under **Agents**, then restart the client. The JSON contains a variable reference, not the token:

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

In **Claude Desktop**, add the same URL under **Customize → Connectors → Add custom connector**, then select OAuth or the protected API-key setting with **Authorization: Bearer**. Remote connectors are configured there, rather than by pasting Cursor's JSON into `claude_desktop_config.json`. Claude's remote connector requires a publicly reachable HTTPS endpoint on port 443; a private LAN endpoint needs a local client instead.

Use only the permissions the agent needs. The optional restricted Node host supports Bearer authentication, not native OAuth. See [client setup and verification](docs/MCP-QUICKSTART.md#client-configuration-examples) for details and the client documentation.

## Technical reference

See the [technical functional specification](docs/TECHNICAL-FUNCTIONAL-SPECIFICATION.md) for all 49 MCP tools, browser and administration functions, permissions, dependencies, storage behavior and limits.

## Project workflow

Create a project with an assigned source folder. Import files explicitly, create a working branch, and open your own workspace. Stage edits, save a version and open a change request. Reviews refer to exact source and target versions; changed versions require renewed review. See [projects and Git export](docs/REPOSITORIES.md).

A protected branch prevents direct edits. Set **Required independent approvals** to at least one when you also require another identity to approve a merge. A zero value means no independent approval is required.

## Repository layout

| Path | Purpose |
| --- | --- |
| `bubu-data/` | PHP application and browser interface; the web document root |
| `private/config.example.php` | Environment-backed installation template |
| `docs/` | Installation, operation, MCP and testing guides |
| `skills/` | Optional instructions for MCP clients |
| `adapter/` | Optional Python test example for trying the DATA/Brain connection |
| `runtime/` | Optional restricted local PHP/WASM host and macOS startup template |
| `tests/` | Isolated development checks |
| `tools/check_mcp.py` | Read-only check of an explicitly selected MCP endpoint |
| `tools/maintain.php` | CLI cleanup of expired uploads and queued deleted-account storage |

## Storage and deployment

Vault files can be up to 5 GiB through resumable 4 MiB chunks on a 64-bit runtime. Ordinary multipart and inline/Base64 uploads and project objects retain a separate 5 MiB limit. Text previews remain limited to 1 MiB. Large-file downloads stream with HEAD and single-range support. See [large files](docs/LARGE-FILES.md) for storage, quota and hosting requirements.

Small Vault files and legacy temporary uploads are stored in SQLite; large Vault files and resumable chunks use private filesystem objects. These file bodies are not encrypted at rest by the application. Project file objects and authenticator secrets use server-side encryption. Protect the database, backups, sessions and keys; this does not provide end-to-end encryption against the server operator. See [security](SECURITY.md) and [operation](docs/OPERATIONS.md).

Git fast-import export is available. Git clone/push and automatic synchronization between Vault files and project versions are not implemented.

## Agent skills & ecosystem

[BUBU Brain Microstack](https://github.com/bubu-brain-com/bubu-brain) provides local memory over HTTP. The adapter requires an MCP connection to Brain. The standalone kernel URL is not an MCP endpoint. Use separate credentials for each service.


The [BUBU skills repository](https://github.com/bubu-brain-com/skills) includes [bubu-data-mcp](https://github.com/bubu-brain-com/skills/blob/main/skills/bubu-data-mcp/SKILL.md), `umem-rust-core-rest-api` and `pia-mrna-skill-system`. Each skill has a versioned `<name>.lock.json` with integrity hashes.

[BUBU Brain](https://bubu-brain.com) is an optional self-hosted memory server. See the [adapter example](adapter/README.md) to connect it to BUBU DATA.

## Contribute

Focused bug reports, documentation fixes and small improvements are welcome. Read [contributing](CONTRIBUTING.md) and [testing](docs/TESTING.md). Report sensitive security issues privately using the process in [SECURITY.md](SECURITY.md).

The bundled QR generator retains its upstream license in [third-party notices](THIRD-PARTY-NOTICES.md). Separately installed runtime and development dependencies keep their own licenses.

## License

[MIT](LICENSE). You may use, modify and redistribute the code, including commercially, while retaining the copyright and license notice. Third-party notices are listed separately in [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).
