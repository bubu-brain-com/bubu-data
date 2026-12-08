# Testing

Run checks on a disposable checkout, not a live installation. Test databases, credentials and identities are synthetic. Test runs write local fixtures and qa-*.json reports; these are not release input.

`upload-maintenance.cjs` exercises upload throttling and its actual HTTP 429 response, rejection before private chunk writes and full hashing, cleanup for inactive accounts, durable post-deletion cleanup and reopening an existing schema-8 database. The native CLI entry point requires a separate native-PHP execution check; the WASM suite verifies that a non-CLI runtime cannot invoke it.

## Python adapter

With Python 3.10 or later, from `adapter/` run:

```text
python -m unittest -v test_showcase
```

These are focused simulated failure checks: file validation, state conflicts, lost acknowledgements and Brain receipt retries. They do not prove a real deployment, physical reboot or independent human review.

## PHP and interface checks

This project is in development. The checks cover a fresh installation and the current source, not upgrades from previously published releases.

Use Node.js 24.18.0 or later, npm 11.16.0 or later and Git in PATH. Node is only a development dependency. From `tests/` run:

```text
npm ci
npm test
```

The direct package versions are pinned in package.json; package-lock.json fixes the resolved dependency tree. The suite uses isolated PHP 8.3/WASM; it does not send requests to your production DATA service. Installation, syntax, API, OAuth, MCP, signed uploads/downloads, grant revocation, files, repository rights/conflicts, UI DOM and consistency checks run against the current source. The repository UI test exercises all 33 repository operations through the controllers and the real isolated PHP API, including immutable history, independent approval, conflict cancellation and exact-name deletion. This remains separate from a real-browser pass.

Both the test package and optional host package pin PHP-WASM's transitive `ws` dependency to the upstream-patched 8.23.0 through a root override. After installing, `npm audit` checks the current advisory database for that package tree. A clean dependency audit is not a full application security assessment.

The Happy DOM test dependency is pinned to 21.0.4, the fixed patch for [GHSA-834v-8h66-3h79](https://github.com/capricorn86/happy-dom/security/advisories/GHSA-834v-8h66-3h79). It is not part of the PHP application's production runtime.

The optional real Chromium check is separate: `npm run test:browser`. It needs `playwright-core` and either an explicitly configured Chrome/Chromium executable (`BUBU_DATA_BROWSER_EXECUTABLE`) or `@sparticuz/chromium` on a supported host. It is not part of npm test. A DOM check does not establish a real browser pass.

## Deployment acceptance

After installation, check HTTPS and denial without credentials, actual MCP version/tools, separate agent rights, protected review policy, a small write/independent review/readback, consistent backup/restore and service restart preserving the same data. Run these only in an explicitly authorized test project. Record fresh results for the tested source revision.

The Git export test imports a Unicode/quoted filename into a disposable bare repository. It locally disables Git for Windows NTFS-name protection for that bare import only; it does not check out that filename on Windows or change global Git settings.

## Account administration and file contracts

The default suite includes `operator.cjs` and `file-contracts.cjs`. They exercise real isolated HTTP password/TOTP flows, account creation and activation, plan/quota/password changes, customer and administrator two-factor reset, suspension, deletion and later sign-in. An injected SQLite failure must roll back account data and the operator audit entry together. Deletion also checks customer-linked OAuth and temporary upload cleanup. File-contract tests reject non-boolean destructive switches and unknown arguments, check that rejected calls preserve bytes, and verify explicit true/false controls.

## MCP contracts

`mcp-contracts.cjs` reads the real authenticated tool catalogue. It checks all 49 names, input documentation including nested fields, behavior annotations and nonempty output schemas. The official MCP SDK's JSON Schema validator checks actual successful responses in `repository-mcp.cjs`, `file-contracts.cjs` and `uploads.cjs`, including upload protocol variants. These tests also require exact equality between structured results and the existing JSON text. Error results must not expose a successful structured result. Repository calls exercise 30 agent-accessible operations and the three owner-only denials; native URL import remains a separate network check below.

## Continuous checks and security tooling

`.github/workflows/checks.yml` runs on changes to main, pull requests and manual dispatch. Tests run sequentially in one job; superseded runs are cancelled and jobs have explicit time limits. It installs the locked test dependencies, audits the test and optional-host lockfiles, checks PHP syntax, runs the application/MCP suite, native CGI checks, stdio transport checks and synthetic Brain adapter tests.

The following code-scanning job runs CodeQL for JavaScript and Python and Semgrep for PHP, JavaScript and Python. CodeQL does not cover PHP. Actions are pinned to full commit IDs. Semgrep is a development tool pinned in `tools/requirements.txt`, not a production dependency; it uses one worker with explicit memory and per-rule time limits. Its rules and dependency advisory data are fetched from their current upstream services. A passing run establishes results for those checks and that source revision, not absence of all vulnerabilities. Check the actual Actions and code-scanning results after publishing a revision; a workflow file alone is not evidence that a remote run passed.

To run the same Semgrep scan locally in a separate Python 3.10+ virtual environment:

```sh
python3 -m pip install -r tools/requirements.txt
semgrep scan --config=p/php --config=p/javascript --config=p/python --metrics=off --disable-version-check --jobs=1 --timeout=10 --max-memory=768 --error bubu-data runtime adapter tools
```

Dependabot checks the two npm packages, development Python requirements and action references weekly. It proposes changes as pull requests; it does not merge them automatically.

## Native PHP concurrency and URL import

`tests/native-php.py` is an additional integration check using actual independent PHP CGI processes and SQLite. Set `BUBU_PHP_BINARY` to the PHP CLI executable and `BUBU_PHP_CGI` to the CGI executable from an existing, current PHP 8.3+ installation, then run `python tests/native-php.py` from the repository root (`python3` where appropriate). Windows loads the required extensions from that installation's `ext` directory; other hosts use their configured PHP modules. If its cURL build needs a CA bundle, set `BUBU_PHP_CA_FILE` to the trusted bundle path; TLS verification stays enabled.

The check creates only `tests/native-php-fixture/`. Five simultaneous pairs of signed PUTs must each return one 204 and one 409, with exact bytes after finalization. It then imports `https://example.com/` through the real MCP URL handler and verifies stored byte hashes. Set `BUBU_DATA_TEST_PUBLIC_URL` to another small public HTTPS resource when needed. This last check needs public DNS and network access. The ordinary PHP/WASM suite is offline and does not establish a successful external fetch. The native test launches no listener and uses no real account or Bubu Brain.

## Large files and optional host streaming

The default suite includes `large-uploads.cjs`, `uploads.cjs` and `large-upload-ui.cjs`. These check quota/reservations, same-identity start recovery, bounded part semantics, exact hashes, authorization, retries and browser pause/resume behavior in isolated PHP/WASM or DOM fixtures. The official MCP SDK checks all 33 repository tools, including the three owner-only denials, through an HTTP transport.

Run `npm run test:host-stream` separately on macOS or Linux with Node 24.18+ and ordinary local symlink support. This tests the optional Node host's private-object stream behavior. Add `-- --slow-lease` to run the additional 35-second blocked-main-thread heartbeat check. It is separate from the default cross-platform application suite; a Windows environment without symlink privileges does not establish a stream-code failure.

Native deployment acceptance must use a real HTTPS listener with TLS verification enabled. Transfer structurally valid office, image, audio, video, archive and text fixtures through multipart, inline MCP, legacy signed PUT and resumable chunk routes; compare exact downloaded byte counts and SHA-256. Exercise actual 1 MiB, 4 MiB and 5 MiB boundaries, a complete 5 GiB upload and streamed download, interrupted bodies/resume, overlapping retries, concurrent finalization, ranges across part boundaries, current credential revocation, expired sessions, last-reference removal and shared quota across temporary bodies, chunk reservations, files and repository history. Assert filesystem cleanup as well as database state. Sample client and web-worker memory and retain no second full-file fixture or download copy. Bind every result to exact deployed source hashes, and distinguish native HTTP, optional host, browser and simulated adapter evidence.
