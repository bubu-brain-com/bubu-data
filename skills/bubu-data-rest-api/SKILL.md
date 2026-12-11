---
name: umem-rust-core-rest-api
version: 3.0.1-mrna
π-anchor: d6041314d165a53a
description: |
  Operate and query the uMem kernel (umem-rust-core 2.5.x) REST API.
  Activate for: persisting turns, session history, event-context reconstruction,
  memory recall, integrity verification. Requires HTTP/curl.
  **Transcripts:** contracts, write, read, operations (lazy via intent table).
metadata:
  openclaw:
    emoji: "🦀"
    transcripts: [contracts, write, read, operations]
    default-transcript: contracts
    immutable-core: true
---

# uMem REST API — Core DNA

## Intent Table (Promoter → Transcription)
| Intent / Keywords | Transcript |
|--------|-----------|
| "setup", "base url", "tenant", "suchpfade", "window", "fsi", "full" | `references/contracts.md` |
| "schreiben", "write", "message", "session", "dedup", "checkpoint" | `references/write.md` |
| "recall", "suchen", "bite", "rebite", "fenster", "context" | `references/read.md` |
| "integrität", "verify", "stats", "betrieb", "fehler", "import" | `references/operations.md` |

## Immutable Rules (DNA)
1. **Zwei Suchpfade:** `q` ohne `full` = Window; `q` + `full=true` = FSI. **Nie** `full=true` + `from/to` kombinieren.
2. **from/to nur MIT `q`** wirksam; UTC `Z` oder URL-encoded (`%2B`).
3. **BITE-TO-REBITE:** BITE = 1× (`q`, no `full`) → REBITE = **q + from/to, no `full`**, ±30min/−1h/−2h/−5h gestuft. BITE-Fallback: `count: 0` historisch → BITE einmalig mit `full=true`, danach strikt ohne.
4. **Write:** Session zuerst (404); `content` als String (400); `idempotencyKey`/`sourceId` sauber (409 TURN_ID_CONFLICT).
5. **Append-Only:** Korrektur = neue Einträge; State-Dateien nie editieren.
6. **One transcript per turn:** kein zweites Transcript nachladen, außer die Intent-Tabelle wechselt.
