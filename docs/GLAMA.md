# Optional isolated MCP container

The root `Dockerfile` runs an empty, disposable BUBU DATA instance over MCP stdio. It is intended for directory inspection and trying the MCP tools. It does not connect to your existing DATA installation or to BUBU Brain. The normal PHP/HTTPS installation is unchanged.

`runtime/mcp-stdio.py` creates a private temporary directory, copies the application and configuration template into it, generates a new encryption key and inaccessible administrator password, and creates one synthetic account with a scoped agent. This account has a 64 MiB Vault quota. Its agent can read, write, delete, manage folders and create repositories within that account. The randomly generated Bearer token stays inside the process; it is never a build argument, image layer or MCP response.

Each JSON-RPC line is passed to the actual `bubu-data/mcp.php` through PHP CGI, with the generated token. The existing authentication, tool definitions, permissions, SQLite transactions and conflict checks run normally. There is no copied tool catalogue. CGI supplies a local request context directly; no HTTP listener or TLS connection is opened and production HTTPS validation is not disabled.

Only one PHP child runs at a time, with a 35-second timeout. There is no automatic retry of an uncertain write. EOF, an interrupt or SIGTERM waits for or terminates the child and removes the private instance. A forced OS kill cannot run application cleanup; remove the disposable container afterward. Nothing is installed as an autostart service.

## Run locally

```sh
docker build -t bubu-data-mcp .
docker run --rm -i --init --memory=256m --cpus=1 --pids-limit=32 bubu-data-mcp
```

Do not publish ports or mount your real `private/` directory. All data is temporary and is lost when the process exits. For a stdio MCP client, use `docker` as the command and `["run", "--rm", "-i", "--init", "--memory=256m", "--cpus=1", "--pids-limit=32", "bubu-data-mcp"]` as its arguments. The image uses Debian's PHP 8.4 packages (the application requires PHP 8.3 or newer), Python's standard library and an unprivileged user.

Without Docker, an existing PHP CLI and PHP CGI 8.3+ installation with PDO SQLite, OpenSSL, fileinfo, mbstring, Sodium and cURL can run `python3 runtime/mcp-stdio.py`. `BUBU_PHP_BINARY` and `BUBU_PHP_CGI` can select those executables. Both must load the same required extensions and trusted CA configuration. No real DATA credentials are needed.

The temporary storage and 64 MiB quota are choices made for this optional example, not requirements imposed by Glama or limits on a normal DATA installation. Publishing the source or a Glama listing does not provide a hosted DATA service: each user operates their own installation.

This is a single-agent test instance, not a persistent browser deployment. Browser login, OAuth authorization and URLs returned for signed HTTP uploads/downloads require a real HTTPS installation and are not served by this stdio container. Use inline text/Base64 operations for files in this example. The underlying server's 49-tool catalogue remains available; individual operations retain their permission and workflow requirements.

Run the separate native integration check with `python3 tests/test_mcp_stdio.py -v`. It exercises actual tool discovery, UTF-8 write/readback and conflict protection, repository creation, isolation after restart, denial without valid credentials, HTTPS enforcement, malformed/oversized frames, EOF cleanup and termination/reaping of a timed-out child. Missing PHP executables produce an explicit skip, not a pass. These checks do not replace a Docker image build or a Glama build test.

## Glama build configuration

Glama's current build form generates its own Dockerfile and starts a stdio server behind `mcp-proxy`. Merely starting `php -S` on port 8080 does not supply that transport. The form does not need a `/mcp.php` endpoint field for this configuration.

On the [Dockerfile administration page](https://glama.ai/mcp/servers/bubu-brain-com/bubu-data/admin/dockerfile), select `debian:trixie-slim` and use these build steps:

```json
[
  "apt-get update && apt-get install -y --no-install-recommends php8.4-cli php8.4-cgi php8.4-sqlite3 php8.4-mbstring php8.4-curl && rm -rf /var/lib/apt/lists/*"
]
```

CMD arguments:

```json
["python3", "/app/runtime/mcp-stdio.py"]
```

Environment variables schema:

```json
{"type":"object","properties":{},"additionalProperties":false}
```

Placeholder parameters: `{}`. Pin the build to the full tested commit on `main`, after synchronizing the repository. No existing agent token, admin password or production key belongs in the form. Glama supplies the outer proxy and network isolation; this sandbox opens no port itself.

Run **Build** first. Inspect the successful initialization and real tool discovery before creating a Glama release. A Glama release is separate from the GitHub `v2.3.7` source release; it must not move that Git tag. A successful build alone does not prove security or guarantee a particular Discovery Score. See [Glama's release guide](https://glama.ai/blog/2026-03-15-how-to-make-a-release) and [analysis methodology](https://glama.ai/mcp/methodology).
