# Read Paths — Recall & BITE-TO-REBITE

**Setup (selbstständig ladefähig):** `$BASE=http://127.0.0.1:<port>` · Header `X-Tenant-ID: <tenant>` · Pflicht-Param: `q` (Alias `query`) — ohne `q` greifen `from/to` nicht.

## GET /recall parameters
| Param | Effect |
|---|---|
| `q` (alias `query`) | required for filtering to behave (empty q → from/to ignored, most recent returned) |
| `limit` | default 20 |
| `sessionId` | session filter |
| `type` | comma-separated filter (`user,assistant`) — others excluded |
| `from`/`to` | epoch-ms OR ISO-8601; inclusive; one-sided ok; **only effective with `q`** |
| `full` | `true` → FSI (entire history) |

**URL encoding:** `+` in ISO offsets = space in query — send UTC `Z` or `%2B` / `--data-urlencode`.

Response: `{count, totalMatches, query, sessionId, messages:[{content,type,timestamp,sessionId,entryHash,twigId,twigPos,from?,from_id?,model?,piAnchor?}]}`

Also: `/search` (window fulltext), `/fuzzy` (tolerant), `/suggest` (autocomplete, min 2 chars).

## BITE-TO-REBITE (canonical)
```
1) BITE    = ONE semantic call:  GET /recall?q=<TOPIC>&limit=5&full=false
             → anchor timestamp (BITE-ts) from best hit.
2) REBITE  = window reads around BITE-ts WITH the same query. Keep q. NO full.
   RECENT:  GET /recall?q=<TOPIC>&from=<BITE-ts>&to=<BITE-ts+30min>&limit=50
   RETRO:   GET /recall?q=<TOPIC>&from=<BITE-ts-1h>&to=<BITE-ts>&limit=50
   STEPPED: <8 relevant hits → widen RETRO: -1h → -2h → -5h (defined steps,
            never one giant window)
3) MERGE   = RECENT + RETRO.
```
**Never:** dropping `q` in REBITE (`from/to` silently inert!); `full=true` in REBITE; giant single windows.

**Fallback:** if BITE returns `count: 0` for a known historical topic (outside the ~5k window), run BITE **once** with `full=true` to find the anchor, then keep all REBITE steps without `full`.
