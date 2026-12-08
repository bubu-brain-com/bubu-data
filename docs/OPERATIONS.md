# Operation

Run one authoritative DATA database for a project. Multiple clients use its authenticated interface. Do not synchronize live SQLite, WAL or journal files between two writers through a file-sharing tool.

For the optional restricted macOS LAN host, see `../runtime/README.md` and its current-user LaunchAgent template. A native PHP deployment uses its web server's own service management instead.

Keep service binaries/source separate from private configuration, database, sessions, TLS keys and logs. A service restart must reuse the same data directory and APP_SECRET. Application deployment must not silently initialize a fresh empty instance in a different path.

Use the platform's existing service manager to start the host after boot or user login, as appropriate. A current-user macOS LaunchAgent starts after that user logs in; it does not promise service while logged out. Check data retention after service restart and, separately, after an operating-system reboot. The PHP source tree itself installs no startup task and does not alter an existing Brain or file-transfer service.

The optional adapter is invoked for one prepared job. It is not a daemon and does not automatically replay mutations at login. Preserve its journal when retrying the same plan. A changed plan requires a separate intentionally prepared job. Lost remote acknowledgements are reconciled rather than blindly committed again.

## Backup and restore

Take a consistent SQLite backup using SQLite's supported backup mechanism or stop the writer cleanly before copying the database and necessary journal state. Include private/data/large-objects/ with the database: it contains file bytes referenced by metadata. Include unfinished large-uploads/ only when retaining resumable sessions, with the matching database rows. Back up the APP_SECRET and private configuration separately with restricted access. Include any externally referenced original artifacts and adapter journals. A commit export alone is not a full service backup.

Test restoration to a separate private location with the same secret, verify representative file bytes and hashes, repository heads, grants and review policy, then remove the disposable restore. Keep the last known working backup until the new deployment passes readback. Do not expose a backup through the web document root or commit it to source control.

## Limits and failure states

Run storage maintenance independently of customer traffic. With native PHP CLI and the same private configuration, environment and service identity as the web application, run:

```sh
php tools/maintain.php --limit=100
```

Configure the existing platform scheduler to run this every five minutes. For example, a service-account cron entry can use an absolute installation path:

```cron
*/5 * * * * /usr/bin/php /srv/bubu-data/tools/maintain.php --limit=100
```

The command removes expired chunk uploads across active and inactive accounts, processes expired read leases and retries queued storage cleanup for deleted accounts. Each invocation processes at most the selected batch size (1–1,000). Repeat or increase the batch when pending counts remain. It emits JSON counts and returns 0 when drained, 1 for pending work or a maintenance failure, and 2 for invalid arguments. Alert on repeated nonzero exits, increasing pending counts and a missed scheduled run. The source does not install a scheduler automatically. The restricted PHP/WASM host does not supply a native PHP CLI; configure a separate trusted native-PHP maintenance invocation against the same private state when using that host.

Account deletion and its cleanup-queue record commit together. Filesystem cleanup follows the commit. Unexpected child names or symlinks are preserved and reported as pending, while other valid generated objects can still be cleaned. Inspect unexpected private entries before removing them; rerun maintenance after remediation. A pending cleanup warning does not mean that the already committed account deletion was rolled back.

Large uploads share per-customer budgets over a rolling 60-second window: 512 PUTs, 240 status reads, 60 cancellations and 12 open-upload completions. Completion also allows at most three expensive attempts per upload per window. HTTP throttling returns 429 with `Retry-After: 60`; wait and resume rather than start another upload. A completed receipt can be read again without another full hash. Each PUT verifies one bounded chunk in memory before writing accepted private bytes. Destination conflicts are checked before full-file hashing and checked again inside publication's transaction.

The browser honors `Retry-After` and retries the same request at most three times automatically. Pause cancels a pending retry. If the limit continues to be exhausted, wait for the displayed server delay before using Retry upload; the existing session and acknowledged parts remain available.

## Disk capacity and monitoring

Account quotas limit logical use; they are not an installation-wide physical disk limit. A quota increase does not create disk space. Put private DATA storage on a dedicated volume or enforce an operating-system filesystem quota for its service account when a hard installation-wide ceiling is required. Monitor free bytes, free inodes where applicable, database/WAL growth, temporary uploads, archive space and backup growth through the platform's monitoring system. Keep backups on independently budgeted storage.

Set warning and critical thresholds and deliver an alert before capacity is exhausted; for example, warn below 20% free space and escalate below 10%, with an additional absolute reserve sized for current workloads. With sufficiently large account allowances, one account can reserve eight concurrent uploads of up to 5 GiB each. Capacity planning must include all customers, unfinished uploads, SQLite journals, bounded archive generation and operational headroom. Shared immutable file bytes can reduce physical use, but logical quotas do not guarantee that the disk can satisfy all granted allowances. Investigate rising expired-upload or cleanup-queue counts rather than raising quotas to hide them.

Use the optional host's `/healthz` for process readiness. For native hosting, configure web-server/process checks and a separate authenticated readback monitor appropriate to the installation. Readiness alone does not establish retained data integrity or sufficient disk capacity.

`repo_read_file` previews are limited to 1 MiB; use authorized downloads for larger objects. Signed download URLs expire and must not be used as permanent identity. Git fast-import export is bounded to 100 MiB of reachable object bytes plus metadata, with a separate metadata bound of 16 MiB. A set of individually uploadable files can exceed the export limit.

If the source is missing, rights are denied, hashes disagree, the workspace changed or a remote result is unknown, stop and inspect the visible state. Reconcile an unknown operation result before retrying a mutation.

Opening a newer database with older application code is not a supported downgrade procedure. Restore a matching source version and consistent pre-upgrade backup of database, object directories and configuration instead. Keep the required crypto backend and APP_SECRET unchanged, and verify file readback before replacing the running installation.

## Operator activity

Successful administrator sign-ins, two-factor setup, sign-outs and account changes are recorded in `operator_audit_log`. The administrator page shows the latest 50 entries. Account changes and their audit entry commit together. Deleting an account removes its files, agents, project data, customer activity, temporary uploads and customer-linked OAuth codes/tokens; operator entries retain only the account ID, action and time. Passwords, activation keys, authenticator secrets and tokens are never recorded there. Protect and retain the database according to your local operating policy.

Folder moves/deletes and agent file lists use bound literal path ranges with customer/path indexes; `%` and `_` are ordinary name characters. Full folder-tree and customer overview screens still enumerate the relevant account metadata by design. They are intended for a small local PHP/SQLite installation, not an unbounded shared document service.
