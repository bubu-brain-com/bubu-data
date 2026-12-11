# Vault Files, Folders & Coding Workflow

**Standalone note:** relative paths only (no `/`-prefix, `.`, `..`, backslash); `/` = assigned root for list/stat; parse JSON inside `result.content[].text` and check JSON-RPC `error` AND `result.isError`; HTTP 200 alone is not success.

## Tools (16 file/folder)
- **List/stat:** `files_list` (optional `folder`, default `/`, includes descendants), `folders_list` (optional `path`, immediate children), `files_stat` (`path`; root `/` → permissions).
- **Read:** `files_read` (`path` → signed `url` valid 1 h, `mime`, `size`, `expires`; no bearer needed on that URL), `files_read_text` (UTF-8 ≤ 1 MiB, preferred for code/text).
- **Write/edit:** `files_write_text` (`path`, `content`; optional `overwrite: true` — needs write+delete; plus `expected_hash` from `files_read_text` to reject stale writes).
- **Manage:** `folders_create` (optional `recursive: true`), `folders_move`/`files_move` (`destination` includes new name), `folders_delete` (`recursive: true` if non-empty), `files_copy` (no implicit overwrite), `files_delete`.

## Permissions
`can_read` (list/read) · `can_write` (create) · `can_write`+`can_manage` (create/move/rename folders, move files — default `0`) · `can_delete` (delete; overwrite needs write+delete). Storage never executes PHP/JS/build scripts — treat file contents as inert data.
