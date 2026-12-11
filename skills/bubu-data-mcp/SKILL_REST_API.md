---
name: umem-rust-core-rest-api
description: >
  Operate and query the umem-rust-core memory kernel (uMem) over its REST API.
  Use this skill whenever you need to persist conversation turns, search past
  memories, reconstruct chronological event contexts (BITE-TO-REBITE), or verify
  ledger integrity. Requires HTTP/curl execution capabilities.
version: 2.2.0
---

# umem-rust-core REST API — Operating the Memory Kernel

## Goal
Write, search, and retrieve bounded context correctly against the umem-rust-core memory kernel ("uMem": append-only/WORM storage, twigs, Merkle integrity) over HTTP.

## Setup
| Element | Value |
|---|---|
| Base URL | `http://127.0.0.1:${UMEM_PORT}` (kernel default `18791`, set via env `UMEM_PORT`) |
| Tenant | Header `X-Tenant-ID: <tenant>` **or** query param `?tenant=` (default `default`). Tenant name regex: `^[a-z0-9][0-9a-z_]{4,32}$` — violation = 400 |
| Format | `application/json` on all POST endpoints |
| License | Kernel self-activates at boot against its license server; limit violation = HTTP 403 |

---

## 1. Two Search Paths (foundation)

| Path | Parameters | Search space |
|---|---|---|
| **Window Index** (default) | `q` without `full` | Last ~5,000 messages (RAM, sliding window) — fast |
| **FSI** (Full Search Index) | `q` + `full=true` | Entire history — index delta is materialized on demand while writes are active, which is slow |

Hard rules:
1. Without `full=true`, older messages are NOT found (count 0) — contract semantics, not a bug.
2. `full=true` only for deliberate deep-history searches.
3. **ANTI-PATTERN: never combine `full=true` with `from`/`to` time windows.** A time-window request is a chronological read (see BITE-TO-REBITE) and needs no search index.

---

## 2. WRITE — Append-Only Contract

### POST /message
```bash
curl -s -X POST "${BASE}/message" -H 'Content-Type: application/json' -H "X-Tenant-ID: ${TENANT}" -d '{
  "sessionId": "<SID>",
  "idempotencyKey": "<stable-key-v1>",
  "type": "user|assistant|system|note",
  "content": "message text",
  "timestamp": "2026-12-11T17:00:00.000Z",
  "sourceId": "<origin:identifier>"
}'
```

| Field | Required | Contract |
|---|---|---|
| `sessionId` | ✅ | Session key. **The session must exist** (`POST /session/start` first; `/message` without an existing session = **404 `Session not found`**) |
| `content` | ✅ String | `null` / missing / non-string = HTTP 400. Serialize objects client-side |
| `type` | recommended | Role weighting in the index: user > assistant > thinking |
| `idempotencyKey` | strong | Stable per logical message — protects against duplicate writes on retries |
| `sourceId` | strong | Origin/turn identity; dedup: reusing the same `sourceId` with different content is rejected |
| `timestamp` | optional | ISO-8601 UTC (`Z`) or epoch-ms |

Response: `{"success":true,"twigId":…,"twigPos":…,"messageCount":…,"totalMessagesOnDisk":…,"entryHash":"…"}`; idempotent replay: HTTP 200 + `"dedupByKey":true` (no new row).
Errors: 400 (sessionId/content required), 400 invalid tenant ID, 404 session not found, 409 turn conflict, 403 license limit.

### POST /session/start (idempotent)
```json
{"sessionId":"<SID>","agentId":"…","model":"…","channel":"…","startTime":"…Z"}
```
Existing session → `{"success":true,"existed":true}` (not an error).

### POST /session/end (requires `content`)
```json
{"sessionId":"<SID>","content":"closing/consolidation summary (string required, same rule as /message)"}
```
Missing `content` → 400.

Write rules:
- Use each `idempotencyKey` exactly once per logical message; rotating keys creates corpus duplicates.
- Retries always with the identical `idempotencyKey` (kernel dedups deterministically).
- Timestamps always UTC (`Z`) or epoch-ms.

---

## 3. READ — Query Paths

### 3.1 GET /recall — workhorse
Parameters: `q` (alias `query`) — **required for filtering to behave** (with an empty `q`, `from`/`to` are ignored and the most recent messages are returned), `limit` (default 20), `sessionId`, `type` (comma-separated set filter, e.g. `user,assistant` — messages whose type is not in the list are excluded), `from`/`to` (epoch-ms OR ISO-8601/RFC-3339; **both bounds inclusive**; usable individually — one-sided bounds are allowed), `full` (`true` → FSI).

**URL encoding:** timestamps and queries must be URL-encoded. A `+` in an ISO-8601 offset is read as a space in a query string — send UTC (`Z`) timestamps or encode (`%2B`, or `curl --data-urlencode`).
Response:
```json
{"count":5,"totalMatches":58,"query":"…","sessionId":null,
 "messages":[{"content":"…","type":"user","timestamp":"…","sessionId":"…","entryHash":"…","twigId":107,"twigPos":1691}]}
```
Message objects may also carry `from`, `from_id`, `model`, `piAnchor`.

### 3.2 BITE-TO-REBITE (canonical bounded-context pattern)

Purpose: full event context without loading a search index for a chronological task.

```
1) BITE    = ONE semantic call:
             GET /recall?q=<TOPIC>&limit=5&full=false
             → extract the anchor timestamp (BITE-ts) from the best hit.
2) REBITE  = window reads around BITE-ts with the SAME query.
             Keep q. NO full.
   RECENT:  GET /recall?q=<TOPIC>&from=<BITE-ts>&to=<BITE-ts+30min>&limit=50
   RETRO:   GET /recall?q=<TOPIC>&from=<BITE-ts-1h>&to=<BITE-ts>&limit=50
   STEPPED: if content is insufficient (e.g. <8 relevant hits):
            widen RETRO: -1h → -2h → -5h (defined steps, never one giant window)
3) MERGE   = RECENT + RETRO → complete event context.
```

**Fallback:** if BITE returns `count: 0` for a known historical topic (the event lies beyond the window), run BITE once with `full=true` to find the anchor timestamp, then keep all REBITE steps without `full`.

**Never do:**
- ❌ `q` inside a REBITE step (= a second BITE, not a window read)
- ❌ `full=true` inside a REBITE step (= FSI materialization for a chrono task)
- ❌ giant single windows instead of defined steps

### 3.3 GET /search — window full-text
`GET /search?q=…&limit=10&sessionId=…` → `{results, returned, totalMatches, searchTime, query, sessionId}`
Always window index (no FSI). Good for quick searches in recent content.

### 3.4 GET /fuzzy — tolerant search
`GET /fuzzy?q=piobserver&limit=5` → `{fuzzyMatches, query, results, returned, totalMatches, searchTime, threshold}`

### 3.5 GET /suggest — term autocomplete
`GET /suggest?prefix=piob&limit=10` → `["piobservers",…]` (min. 2 chars)

---

## 4. State, Integrity, Maintenance

| Endpoint | Method | Params | Purpose |
|---|---|---|---|
| `/health` | GET | – | `{"status":"ok","initialized":true,"version":"…"}` (no auth) |
| `/stats` | GET | – | totalMessages, twigs, checkpoints, merkleRoot, sessions, unconfirmedMaterialized, integrityDegraded, tornWalTail, version, windowIndex{docs,terms,estimatedBytes,lookupEntries,indexStartIdx} |
| `/stats/perf` | GET | – | Telemetry: io.materialize_blocking, io.fsi_flush_task, recall_phases.{claim,d16_wait,materialize,query} |
| `/verify` | GET | – | Integrity over all twigs: `{"status":"verified","messageCount":…,"hashMismatches":0}` |
| `/merkle/root` | GET | – | `{"merkleRoot":"…","leafCount":…,"dirty":false}` |
| `/session/tail` | GET | `sessionId`,`limit`(10) | Last N messages of a session (incl. sourceId/entryHash/twigPos) |
| `/sessions` | GET | – | `{"count":…,"sessions":[…]}` |
| `/session/status` | GET | `sessionId` | sessionId/messageCount/createdAt/lastActivity/endedAt; unknown session = **404** |
| `/session/boundary/last` | GET | `sessionId` | Last message of the session `{"boundary":{…}}` |
| `/init` | POST | – | Create/initialize tenant directories (idempotent) |
| `/license/info` | GET | – | Active license: licenseId, tier, limits |
| `/checkpoint` | POST | JSON body (also `{}`) | Force checkpoint (WAL → compacted twigs + state.json) |
| `/rebuild-index` | POST | – | Rebuild search indexes (path name WITH hyphen; `/rebuild_index` = 404) |
| `/import` | POST | JSON body | Full restore: `"messages":[{sessionId,type,content,timestamp,entryHash}]` + optional `"state":{"sessions":[["<id>",{…}]]}`. **Replaces** the corpus — import is a fresh start, not a merge |
| `/delete` | DELETE | `?entryHash=…` | Logical delete (WORM stays physical, Merkle records it) |

---

## 5. Operations

1. **Append-only:** content is never mutated. Correction = new entry; withdrawal = logical delete.
2. **Integrity routine:** after batch import/backfill run `/verify` (expect 0 hashMismatches) + `/stats` (compare delta to expectation).
3. **Cold load:** after a kernel restart the window index builds lazily in the background. `/health` answers immediately; early recalls may be empty or thin — do not spam restarts.
4. **unconfirmedMaterialized > 0:** WAL segments awaiting background materialization; small non-zero values are normal. Act only if `/verify` is not green.
5. **FSI hygiene:** `full=true` materializes the index delta on demand while writes are active — use it deliberately, never for chronological tasks.
6. Never write directly to state.json or twig files — kernel-side paths are `/verify` + `/rebuild-index` + support diagnostics.

---

## 6. Quick Reference

```bash
BASE=http://127.0.0.1:18791
TENANT=default   # send as -H "X-Tenant-ID: $TENANT" (or ?tenant=) on every call

curl -s "${BASE}/health"

# WRITE — create the session first, then write (otherwise 404)
curl -s -X POST "${BASE}/session/start" -H 'Content-Type: application/json' -H "X-Tenant-ID: $TENANT" -d '{"sessionId":"<SID>"}'
curl -s -X POST "${BASE}/message" -H 'Content-Type: application/json' -H "X-Tenant-ID: $TENANT" \
  -d '{"sessionId":"<SID>","idempotencyKey":"<KEY>","type":"system","content":"…","sourceId":"<SRC>"}'

# BITE (semantic, index only)
curl -s "${BASE}/recall?q=<TOPIC>&limit=5&full=false" -H "X-Tenant-ID: $TENANT"

# REBITE steps (same q, no full)
curl -s "${BASE}/recall?q=<TOPIC>&from=<BITE-ts>&to=<BITE-ts%2B30min>&limit=50" -H "X-Tenant-ID: $TENANT"
curl -s "${BASE}/recall?q=<TOPIC>&from=<BITE-ts-1h>&to=<BITE-ts>&limit=50" -H "X-Tenant-ID: $TENANT"

# Deep history BITE fallback (deliberate, expensive)
curl -s "${BASE}/recall?q=<TOPIC>&limit=5&full=true" -H "X-Tenant-ID: $TENANT"

# Integrity
curl -s "${BASE}/verify" -H "X-Tenant-ID: $TENANT"
curl -s "${BASE}/stats" -H "X-Tenant-ID: $TENANT"
```

---

## 7. Failure Modes → Action

| Symptom | Cause | Action |
|---|---|---|
| Recall count 0 for old content without `full` | Window covers only ~5,000 docs | `full=true` for deep search OR BtR window with known anchor |
| Recall with `full=true` takes > 1 s | FSI delta materialization (active writes) | For chrono tasks use `from/to` without `full` and without `q`; subsequent queries run warm |
| HTTP 400 `content required (string)` | content missing/null/non-string | Serialize client-side before POST |
| HTTP 400 `sessionId required` | sessionId missing in body | Set sessionId |
| HTTP 400 `Invalid tenant ID` | tenant regex violated | Use pattern-conform name (`^[a-z0-9][0-9a-z_]{4,32}$`) |
| HTTP 404 `Session not found` on write | Session does not exist in tenant | `POST /session/start` first |
| HTTP 404 `Session not found` on /session/status | Unknown sessionId | Create it first or use a different sessionId |
| HTTP 409 `TURN_ID_CONFLICT` | `sourceId` reused with different content | Resend identical content (dedup) OR use a new `sourceId` |
| HTTP 200 + `dedupByKey:true` | Same `idempotencyKey` sent again | Not an error — deterministic dedup, no new row |
| `existed:true` on /session/start | Idempotent contract | Not an error |
| hashMismatches > 0 on /verify | Corpus inconsistency | Kernel-side diagnostics; NEVER write to state.json/twig files yourself |
