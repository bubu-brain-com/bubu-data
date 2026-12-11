# Write — Append-Only Contract

**Setup (selbstständig ladefähig):** `$BASE=http://127.0.0.1:<port>` · Header `X-Tenant-ID: <tenant>` (regex `^[a-z0-9][0-9a-z_]{4,32}$`) · `Content-Type: application/json` auf allen POSTs.

## Endpoints
1. **Start session (idempotent):** `POST /session/start` — body `{"sessionId":"<SID>", ...}`. Existing session → `{"success":true,"existed":true}` (not an error).
2. **Write message:** `POST /message` — required: `sessionId` (else 404), `content` as **string** (else 400). Strongly recommended: `type` (`user|assistant|system|note`; weighted `user > assistant > thinking`), `idempotencyKey` (stable per logical message), `sourceId` (origin/turn id), `timestamp` (ISO-8601 UTC `Z`).
   - Dedup: same `idempotencyKey` → HTTP 200 `"dedupByKey":true`.
   - Reused `sourceId` with different content → **HTTP 409 `TURN_ID_CONFLICT`** (resend identical payload, or use a new turn id).
3. **End session:** `POST /session/end` — body `{"sessionId":"<SID>","content":"<closing summary (required string)>"}`.
4. **Checkpoint (session-scoped):** `POST /checkpoint` — body `{"sessionId":"<SID>","content":"<summary string>"}` (both required).

## Tenant header (all requests)
`X-Tenant-ID: <tenant>` (default `default`; regex `^[a-z0-9][0-9a-z_]{4,32}$`, else 400 `INVALID_TENANT_ID`).

## Snippet
```bash
curl -s -X POST "$BASE/session/start" -H 'Content-Type: application/json' -H "X-Tenant-ID: default" -d '{"sessionId":"<SID>"}'
curl -s -X POST "$BASE/message" -H 'Content-Type: application/json' -H "X-Tenant-ID: default" \
  -d '{"sessionId":"<SID>","idempotencyKey":"<KEY>","type":"user","content":"<string>","sourceId":"<SRC>"}'
```
