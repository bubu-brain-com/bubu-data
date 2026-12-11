# Operations — State, Integrity, Maintenance

**Setup (selbstständig ladefähig):** `$BASE=http://127.0.0.1:<port>` · Header `X-Tenant-ID: <tenant>` (regex `^[a-z0-9][0-9a-z_]{4,32}$`) · GETs ohne Body, POSTs mit `Content-Type: application/json`.

## Read-only state
- `GET /health` · `GET /stats` · `GET /stats/perf` · `GET /license/info`
- `GET /verify` (all twigs; expect `hashMismatches: 0`) · `GET /merkle/root`
- `GET /sessions` · `GET /session/status?sessionId=…` · `GET /session/tail?sessionId=…&limit=10` · `GET /session/boundary/last?sessionId=…`

## Mutating operations
- `POST /init` (idempotent tenant setup)
- `POST /checkpoint` — body `{"sessionId":"<SID>","content":"<string>"}` (session-scoped)
- `POST /rebuild-index` — body `{}` (hyphen in path!)
- `POST /import` — body `{"messages":[…],"state":{…}}` — **replaces** the entire corpus, no merge
- `DELETE /delete?entryHash=…` — logical delete (physical WORM remains; Merkle records it)

## Operational rules
- **Cold load:** after restart the window index builds lazily; early empty recalls are normal — do not spam restarts.
- **WAL materialization:** small `unconfirmedMaterialized > 0` in `/stats` is harmless unless `/verify` fails.

## Failure modes → action
| Symptom | Cause | Fix |
|---|---|---|
| `400 content required (string)` | content missing/non-string | serialize client-side |
| `400 INVALID_TENANT_ID` | tenant header/query regex mismatch | `^[a-z0-9][0-9a-z_]{4,32}$` |
| `404 session not found` | unknown sessionId | `POST /session/start` first |
| `400 sessionId required` / `content required` (checkpoint) | /checkpoint needs both fields | add `sessionId` + `content` |
| `409 TURN_ID_CONFLICT` | sourceId reused w/ different content | resend identical or new turn id |
| `hashMismatches > 0` | corpus inconsistency | `/rebuild-index`; never edit files |
