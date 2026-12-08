# Large files

The Vault accepts files up to **5 GiB (5,368,709,120 bytes)** through resumable uploads. A 64-bit PHP runtime is required. Each part is at most 4 MiB (4,194,304 bytes), with an exact final remainder. The application hashes each part and the completed file using SHA-256. Files remain inert data, including uploaded source code and archives.

The account must have enough available storage for the entire file. Open uploads reserve that space, including across simultaneous clients. Cancelling or expiring an unfinished upload releases its reservation and partial bytes. Starting a session never replaces an existing destination. Rights, account activation and the assigned folder are checked again during use; revocation can prevent an unfinished upload from continuing.

## Browser and MCP

The browser uses the existing signed-in, CSRF-protected `api.php` actions `upload_capabilities` and `upload_start`. Start accepts `parent`, `name`, decimal `size`, `mime`, and optional validated `relative_path` for directory uploads. Its `upload` result contains an `artifact_id`, a temporary `upload_url`, `chunk_size`, `max_size`, expiry and acknowledged `parts`.

For MCP, `files_upload_session` preserves its single-PUT behavior up to 5 MiB. Larger files return `protocol: "chunks-v1"` and the same session metadata. Use the returned URL as a temporary credential:

| Request | Behavior |
| --- | --- |
| `GET upload_url` | Status and acknowledged part numbers, sizes and SHA-256 values |
| `PUT upload_url&part=N` | Raw part bytes with `X-Chunk-SHA256` and exact Content-Length |
| `POST upload_url` | JSON `{"action":"complete"}`, optionally including whole-file `sha256` |
| `DELETE upload_url` | Cancel an unfinished upload |

Part numbers start at zero. An identical retry is accepted; conflicting bytes are rejected. Compare the selected local file's existing part hashes before resuming. Completion verifies all parts in order and atomically publishes one file. Repeating an acknowledged completion returns the same receipt. No partial upload appears as a finished Vault file. Sessions expire after 24 hours; start a new session if necessary. A completed file has the normal file permissions and an independent lifetime.

MCP clients may instead call `files_upload_finalize` with `artifact_id` and optional whole-file `sha256`. Small legacy and chunked sessions remain distinct. The browser and client must not build a whole-file ArrayBuffer or Base64 string. A browser can hash one part at a time with Web Crypto; the server computes the whole-file digest incrementally.

## Downloads and other operations

Use the ordinary browser download or `files_read` signed URL. Large-file downloads stream from private objects and support HEAD and one byte range, including ranges across part boundaries. Copying a large file preserves its immutable content while charging the logical size to the destination; moving it preserves current folder authorization. Removing the final reference makes the private object eligible for cleanup. Active trusted-host download leases retain data until the stream ends or a crashed lease expires.

Inline/Base64 and legacy multipart uploads retain a 5 MiB limit. Text previews remain limited to 1 MiB. Project objects retain their existing 5 MiB bound; importing a larger Vault file into a project is explicitly rejected. Aggregate archive creation also remains bounded and does not inline a large Vault object: download that file separately. These limits do not restrict storing an existing archive as an opaque large file.

## Deployment and storage

Small completed files remain SQLite BLOBs. Larger files reference immutable parts in `private/data/large-objects/`; temporary parts use `large-uploads/`. Keep these directories outside the web root, owner-only and consistent with the database. File contents retain the existing unencrypted-at-rest policy. Ordinary request buffers need only support one 4 MiB part; completion may hash for up to 300 seconds. Neither PHP nor an optional host should buffer a complete 5 GiB request or response.

The optional trusted Node host consumes a private streaming descriptor only after PHP has performed authentication, scope and range checks. It streams with backpressure and maintains a private read lease. That internal mode is never enabled by public request headers or query parameters, and its metadata must never be returned to the browser. Native PHP streams directly.

Accepted legacy signed-upload bodies count toward the same customer quota as saved Vault files, repository history and active chunk reservations. Publication transfers that charge from the temporary body to the saved file in one transaction. A quota or checksum failure preserves the unexpired body for a later retry; consumed upload URLs remain single-use. The optional `sha256` finalize argument validates both legacy signed and chunked uploads.
