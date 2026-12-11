# Contracts — Setup & Two Search Paths

## Connection setup
- **Base URL:** `http://127.0.0.1:${UMEM_PORT:-PORT}`
- **Tenant:** header `X-Tenant-ID: <tenant>` or `?tenant=<tenant>` (default `default`; regex `^[a-z0-9][0-9a-z_]{4,32}$`)
- **Payload:** `Content-Type: application/json` on all POSTs

## Two search paths (`GET /recall`)
| Path | Trigger | Scope | Speed |
|---|---|---|---|
| **Window index** (default) | `q` without `full` | last ~5.000 messages (RAM) | fast |
| **Full search index (FSI)** | `q` + `full=true` | entire history | fast warm, slow under delta writes |

**Never combine** `full=true` with `from`/`to` — chronological windows need no search index; `from`/`to` only work with `q` present.

## BITE-TO-REBITE in one line
BITE = one semantic call (`q&full=false`) → REBITE = chronological windows around the anchor timestamp, same `q`, no `full`, stepped −30min/−1h/−2h/−5h. See `references/read.md`.

## Session contract
Sessions first (404 otherwise): `POST /session/start` → `POST /message` → `POST /session/end`. Details in `references/write.md`.
