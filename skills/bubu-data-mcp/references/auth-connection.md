# Auth & Connection Lifecycle

**Standalone note:** POST JSON-RPC 2.0 only; `Accept: application/json, text/event-stream`; single object per request (no batches).

## Authentication
- Prefer an existing MCP OAuth connection (client handles login, 2FA, refresh).
- Direct bearer: read token from secret store → `Authorization: Bearer <TOKEN>` (exactly one space; no quotes/brackets). Agent tokens use `dv-` + 48 hex — do not enforce that shape on OAuth tokens.
- Never extract browser credentials; never forward the MCP bearer header to signed download URLs.

## Handshake (custom client)
1. `initialize` (`protocolVersion: "2025-06-18"`, `capabilities: {}`, `clientInfo`) → HTTP 200.
2. Set header `MCP-Protocol-Version` to the negotiated version; send `notifications/initialized` → HTTP 202, empty body.
3. `tools/list` → inspect live schemas; `ping` → `{"jsonrpc":"2.0","id":3,"result":{}}`.

GET/DELETE return HTTP 405 by design (no persistent SSE stream) — not a POST failure.
