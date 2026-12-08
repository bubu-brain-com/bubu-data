"""One prepared DATA workspace, three files, one commit and one Brain receipt.

Credentials come from environment variables, not the plan file.
"""
import argparse
import base64
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request


def encoded(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()


def sha(data):
    return hashlib.sha256(data).hexdigest()


class Stop(RuntimeError):
    pass


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        raise Stop("REDIRECT_REJECTED")


class MCP:
    def __init__(self, profile):
        self.profile = profile
        url = urllib.parse.urlsplit(profile["url"])
        if url.username or url.password or url.query or url.fragment:
            raise Stop("INVALID_ENDPOINT")
        if url.scheme != "https" and not (url.scheme == "http" and url.hostname in ("127.0.0.1", "::1", "localhost")):
            raise Stop("HTTPS_REQUIRED")
        self.opener = urllib.request.build_opener(
            urllib.request.ProxyHandler({}), NoRedirect(),
            urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=profile.get("ca_file"))))

    def rpc(self, method, params):
        headers = {"Content-Type": "application/json", "Accept": "application/json, text/event-stream",
                   "MCP-Protocol-Version": "2025-06-18"}
        if self.profile.get("arguments", {}).get("tenantId"):
            headers["x-tenant-id"] = self.profile["arguments"]["tenantId"]
        if self.profile.get("token_env"):
            token = os.environ.get(self.profile["token_env"])
            if not token:
                raise Stop("CREDENTIAL_MISSING")
            headers["Authorization"] = "Bearer " + token
        request = urllib.request.Request(self.profile["url"], encoded(
            {"jsonrpc": "2.0", "id": 1, "method": method, "params": params}), headers)
        try:
            with self.opener.open(request, timeout=30) as reply:
                raw = reply.read(8 * 1024 * 1024 + 1)
            if len(raw) > 8 * 1024 * 1024:
                raise Stop("RESPONSE_TOO_LARGE")
            if raw.lstrip().startswith(b"data:") or raw.lstrip().startswith(b"event:"):
                raw = next(line[5:].strip() for line in raw.splitlines() if line.startswith(b"data:"))
            result = json.loads(raw)
        except urllib.error.HTTPError as error:
            raise Stop("HTTP_" + str(error.code)) from None
        except (OSError, ValueError, StopIteration):
            raise Stop("CONNECTION_RESULT_UNKNOWN") from None
        if result.get("error"):
            raise Stop("RPC_REJECTED")
        return result["result"]

    def call(self, tool, args):
        result = self.rpc("tools/call", {"name": tool, "arguments": {**self.profile.get("arguments", {}), **args}})
        if result.get("isError"):
            raise Stop("TOOL_REJECTED:" + tool)
        if "structuredContent" in result:
            return result["structuredContent"]
        return json.loads(next(item["text"] for item in result["content"] if item["type"] == "text"))


def save(path, state):
    temporary = path.with_suffix(".tmp")
    with temporary.open("wb") as out:
        out.write(encoded(state) + b"\n")
        out.flush()
        os.fsync(out.fileno())
    os.replace(temporary, path)
    if os.name != "nt":
        fd = os.open(path.parent, os.O_RDONLY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)


@contextmanager
def locked(path):
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.with_suffix(".lock").open("a+b") as lock:
        lock.seek(0)
        lock.write(b"0")
        lock.flush()
        lock.seek(0)
        try:
            if os.name == "nt":
                import msvcrt
                msvcrt.locking(lock.fileno(), msvcrt.LK_NBLCK, 1)
            else:
                import fcntl
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            raise Stop("JOB_ALREADY_RUNNING") from None
        try:
            yield
        finally:
            if os.name == "nt":
                lock.seek(0)
                msvcrt.locking(lock.fileno(), msvcrt.LK_UNLCK, 1)


def inputs(plan):
    root = Path(plan["source_root"]).resolve()
    files, changes, kinds = [], [], []
    for item in plan["files"]:
        path = PurePosixPath(item["path"])
        if (str(path) != item["path"] or not path.parts or path.is_absolute()
                or any(p == ".." or p.lower() == ".git" for p in path.parts)
                or "\\" in str(path) or any(ord(c) < 32 for c in str(path))):
            raise Stop("INVALID_REPOSITORY_PATH")
        source = (root / item["source_path"]).resolve()
        if not source.is_relative_to(root):
            raise Stop("SOURCE_OUTSIDE_ROOT")
        data = source.read_bytes()
        if not data or len(data) > 5242880 or len(data) != item["byte_length"] or sha(data) != item["sha256"]:
            raise Stop("HASH_OR_LENGTH_MISMATCH")
        kind = path.suffix.lower()
        if kind == ".png" and not data.startswith(b"\x89PNG\r\n\x1a\n"):
            raise Stop("INVALID_PNG")
        if kind == ".mp4" and data[4:8] != b"ftyp":
            raise Stop("INVALID_MP4")
        if kind == ".txt":
            data.decode("utf-8", errors="strict")
        kinds.append(kind)
        files.append({"path": str(path), "sha256": sha(data), "byte_length": len(data), "source_kind": "direct_file"})
        changes.append({"op": "put", "path": str(path), "encoding": "base64", "content": base64.b64encode(data).decode()})
    if sorted(kinds) != [".mp4", ".png", ".txt"] or len({f["path"] for f in files}) != 3:
        raise Stop("PILOT_REQUIRES_PNG_MP4_TEXT")
    if len(encoded(changes)) > 7 * 1024 * 1024:
        raise Stop("PILOT_BATCH_TOO_LARGE")
    return files, changes


def run(plan, journal, data, brain):
    """Caller holds the journal lock. Workspace/branch must already be prepared."""
    if not re.fullmatch(r"[A-Za-z0-9._-]{1,80}", plan["intent_id"]):
        raise Stop("INVALID_INTENT_ID")
    files, changes = inputs(plan)
    signature = sha(encoded(plan))
    state = json.loads(journal.read_text(encoding="utf-8")) if journal.exists() else {
        "plan_sha256": signature, "stage": "PREPARED", "files": files}
    if state["plan_sha256"] != signature:
        raise Stop("PLAN_CHANGED")
    source = plan["source_ref"]
    original = brain.call("bubu_lookup", {"entryHash": source["entry_hash"]})
    record = original.get("message", {})
    coords = source.get("native_coordinates", {})
    if (not original.get("found") or record.get("restricted") or record.get("deleted")
            or not all(k in coords for k in ("sessionId", "twigId", "twigPos"))
            or any(record.get(k) != coords[k] for k in coords)):
        raise Stop("SOURCE_PENDING")
    if source["core_id"] != plan["brain_source_core"] or source["origin_device_ref"] != plan["brain_origin_device"]:
        raise Stop("SOURCE_MAPPING_MISMATCH")
    repo = {"repo_id": plan["repo_id"]}
    visible = data.call("repo_list", {})["repositories"]
    selected = next((r for r in visible if r["id"] == plan["repo_id"]), None)
    if not selected:
        raise Stop("REPOSITORY_NOT_ACCESSIBLE")
    marker = "BUBU-SHOWCASE-INTENT:" + plan["intent_id"]

    def verify(commit_id):
        remote = data.call("repo_files", {**repo, "commit_id": commit_id})["files"]
        found = {f["path"]: (f["hash"], f["size"]) for f in remote}
        if any(found.get(f["path"]) != (f["sha256"], f["byte_length"]) for f in files):
            raise Stop("COMMITTED_FILES_MISMATCH")

    if state["stage"] == "COMMIT_RESULT_UNKNOWN":
        log = data.call("repo_log", {**repo, "branch": plan["branch"], "limit": 200})
        candidates = [c for c in log["commits"] if c["message"] == marker
                      and c["parents"] == [plan["expected_head"]] and c["actor"] == plan["producer_actor_ref"]]
        if len(candidates) != 1:
            raise Stop("COMMIT_RESULT_UNKNOWN")
        verify(candidates[0]["id"])
        state.update(stage="LINK_PENDING", commit_id=candidates[0]["id"])
        save(journal, state)
    if state["stage"] in ("PREPARED", "STAGED"):
        status = data.call("repo_status", {**repo, "workspace_id": plan["workspace_id"]})
        expected = state.get("workspace_version", plan["expected_version"])
        if (status["workspace_version"] != expected or status["current_head"] != plan["expected_head"]
                or status["base_head"] != plan["expected_head"] or status["branch"] != plan["branch"]):
            raise Stop("WORKSPACE_CONFLICT")
        if state["stage"] == "PREPARED":
            if status["changes"]:
                raise Stop("WORKSPACE_NOT_EMPTY")
            save(journal, state)
            staged = data.call("repo_apply_changes", {**repo, "workspace_id": plan["workspace_id"],
                               "expected_version": expected, "changes": changes})
            state.update(stage="STAGED", workspace_version=staged["workspace_version"])
            save(journal, state)
        state["stage"] = "COMMIT_RESULT_UNKNOWN"
        save(journal, state)  # Durable BEFORE the potentially successful remote call.
        committed = data.call("repo_commit", {**repo, "workspace_id": plan["workspace_id"],
                              "expected_version": state["workspace_version"],
                              "expected_head": plan["expected_head"], "message": marker})
        if committed["commit"]["actor"] != plan["producer_actor_ref"]:
            raise Stop("ACTOR_MISMATCH")
        verify(committed["commit"]["id"])
        state.update(stage="LINK_PENDING", commit_id=committed["commit"]["id"])
        save(journal, state)
    verify(state["commit_id"])
    event_id = sha(encoded([plan["project_ref"], plan["repo_id"], state["commit_id"]]))
    payload = {"schema_version": 1, "event_id": event_id, "project_ref": plan["project_ref"],
               "data_instance_ref": plan["data_instance_ref"], "repo_id": plan["repo_id"],
               "commit_id": state["commit_id"], "source_ref": source, "files": files,
               "technical_review": "PENDING", "publication": "NOT_APPROVED"}
    content = "BUBU_DATA_VERSION_EVENT_" + event_id + "\n" + encoded(payload).decode()
    brain.call("bubu_session_start", {"session_id": "notes"})
    receipt = brain.call("bubu_write", {"content": content, "idempotency_key": event_id,
                                      "sourceId": event_id, "type": "version_link"})
    lookup = brain.call("bubu_lookup", {"entryHash": receipt["entryHash"]})
    if not lookup.get("found") or lookup["message"]["content"] != content:
        raise Stop("LINK_NOT_CONFIRMED")
    state.update(stage="LINKED", brain_entry_hash=receipt["entryHash"])
    save(journal, state)
    return state


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("plan", type=Path)
    parser.add_argument("journal", type=Path)
    args = parser.parse_args()
    plan = json.loads(args.plan.read_text(encoding="utf-8"))
    with locked(args.journal):
        result = run(plan, args.journal, MCP(plan["data"]), MCP(plan["brain"]))
    print(json.dumps(result, indent=2))


if __name__ == "__main__":
    try:
        main()
    except (Stop, OSError, ValueError, KeyError) as error:
        print("Showcase stopped: " + (str(error) if isinstance(error, Stop) else type(error).__name__), file=sys.stderr)
        sys.exit(1)
