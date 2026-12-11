# Error Diagnosis & Recovery

**Standalone note:** log only endpoint, timestamp, versions, method, HTTP status, redacted error text — never secrets. Stop retrying after an unchanged rejection.

| Observation | Action |
|---|---|
| `401` / `-32001` (Bearer required / invalid-or-expired) | verify header syntax without logging secrets; renew via OAuth/secret store; stop after unchanged rejection |
| `403 origin_not_allowed` | admin must check the server origin allowlist — never spoof an origin |
| `405` on GET/DELETE | expected (stateless POST only); do not force SSE |
| `400`/`415` | match `MCP-Protocol-Version` (`2025-06-18`/`2025-03-26`) + `Content-Type: application/json` |
| `-32600`/`-32700`/`-32601`/`-32602` | fix single-object JSON-RPC syntax; refresh `tools/list`; check required args |
| `429` / `-32002` | rate limits: 600 req/60 s per IP, 120 req/min per agent; honor `Retry-After`, else pause ~60 s with jitter |
| read/write `isError: true` | check relative path, `files_stat` permissions (`can_manage`/`can_delete`), size quota, or missing target subfolder |
| signed download fails / `5xx` timeout | reissue `files_read`/`repo_download` once (links 1 h / 15 min); retry reads ≤ 2× with backoff; reconcile writes before retrying |
