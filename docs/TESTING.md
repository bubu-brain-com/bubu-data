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

## Native Windows PHP concurrency and URL import

`tests/native-php.py` is an additional integration check using actual independent PHP CGI processes and SQLite. Set `BUBU_PHP_BINARY` to the PHP CLI executable and `BUBU_PHP_CGI` to the CGI executable from an existing, current Windows PHP 8.3+ installation, then run `python tests/native-php.py` from the repository root (`python3` where appropriate). It loads the required extensions from that installation's `ext` directory. If its cURL build needs a CA bundle, set `BUBU_PHP_CA_FILE` to the trusted bundle path; TLS verification stays enabled.

The check creates only `tests/native-php-fixture/`. Five simultaneous pairs of signed PUTs must each return one 204 and one 409, with exact bytes after finalization. It then imports `https://example.com/` through the real MCP URL handler and verifies stored byte hashes. Set `BUBU_DATA_TEST_PUBLIC_URL` to another small public HTTPS resource when needed. This last check needs public DNS and network access. The ordinary PHP/WASM suite is offline and does not establish a successful external fetch. The native test launches no listener and uses no real account or Bubu Brain.

## Large files and optional host streaming

The default suite includes `large-uploads.cjs`, `uploads.cjs` and `large-upload-ui.cjs`. These check quota/reservations, same-identity start recovery, bounded part semantics, exact hashes, authorization, retries and browser pause/resume behavior in isolated PHP/WASM or DOM fixtures. The official MCP SDK checks all 33 repository tools, including the three owner-only denials, through an HTTP transport.

Run `npm run test:host-stream` separately on macOS or Linux with Node 24.18+ and ordinary local symlink support. This tests the optional Node host's private-object stream behavior. Add `-- --slow-lease` to run the additional 35-second blocked-main-thread heartbeat check. It is separate from the default cross-platform application suite; a Windows environment without symlink privileges does not establish a stream-code failure.

Native deployment acceptance must use a real HTTPS listener with TLS verification enabled. Transfer structurally valid office, image, audio, video, archive and text fixtures through multipart, inline MCP, legacy signed PUT and resumable chunk routes; compare exact downloaded byte counts and SHA-256. Exercise actual 1 MiB, 4 MiB and 5 MiB boundaries, a complete 5 GiB upload and streamed download, interrupted bodies/resume, overlapping retries, concurrent finalization, ranges across part boundaries, current credential revocation, expired sessions, last-reference removal and shared quota across temporary bodies, chunk reservations, files and repository history. Assert filesystem cleanup as well as database state. Sample client and web-worker memory and retain no second full-file fixture or download copy. Bind every result to exact deployed source hashes, and distinguish native HTTP, optional host, browser and simulated adapter evidence.
