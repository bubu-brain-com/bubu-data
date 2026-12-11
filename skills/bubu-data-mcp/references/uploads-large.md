# Standard, URL & Chunked Uploads

**Standalone note:** destination subfolder goes into `name` (relative; legacy `folder` param is not a destination). No idempotency key — on ambiguous failure inspect `files_list` before retrying.

## 1. Standard & URL (≤ 5 MiB)
- Local bytes: `files_upload` (`name`, base64 `bytes`; optional `overwrite: true` needs write+delete). Never send a local filename as `bytes`.
- Public HTTPS URL: `files_upload_url` (`name`, `url` — port 443, public IPv4, no redirects, no auth headers, no internal/loopback/metadata URLs; ≤ 5 MiB).
- Verify `ok: true` + `hash`, `size`, `mime`.

## 2. Resumable chunked (> 1 MiB, up to 5 GiB)
1. `files_upload_session` (`name`, integer `size`, optional `mime`) → upload URL is a temporary secret.
2. ≤ 5 MiB: single `PUT` with exact bytes.
3. > 5 MiB (`protocol: "chunks-v1"`): stream 4 MiB chunks with `?part=N` + header `X-Chunk-SHA256`; `GET` the upload URL to inspect acknowledged parts before resuming.
4. `files_upload_finalize` (`artifact_id`, optional whole-file `sha256`), then verify via `files_stat`.
