"""Focused failure checks. Real PHP/SQLite and two-agent review are separate."""
import copy
import json
from pathlib import Path
import tempfile
import unittest

from showcase import Stop, inputs, locked, run, sha


class Brain:
    def __init__(self):
        self.events = {}
        self.lose_reply = False
        self.offline = False

    def call(self, tool, args):
        if tool == "bubu_lookup":
            if args["entryHash"] == "source":
                return {"found": True, "message": {"sessionId": "chat", "twigId": 1, "twigPos": 2}}
            content = next((v for k, v in self.events.items() if k == args["entryHash"]), None)
            return {"found": content is not None, "message": {"content": content}}
        if tool == "bubu_write":
            if self.offline:
                raise Stop("BRAIN_OFFLINE")
            key = args["idempotency_key"]
            self.events[key] = args["content"]
            if self.lose_reply:
                self.lose_reply = False
                raise Stop("LOST_BRAIN_REPLY")
            return {"entryHash": key}
        return {"success": True}


class Data:
    def __init__(self):
        self.version = 1
        self.files = []
        self.commits = []
        self.lost_commit_reply = False
        self.denied = False
        self.required_approvals = 1
        self.visible = True

    def call(self, tool, args):
        if self.denied:
            raise Stop("HTTP_403")
        if tool == "repo_list":
            return {"repositories": [{"id": "repo", "required_approvals": self.required_approvals}] if self.visible else []}
        if tool == "repo_status":
            return {"workspace_version": self.version, "current_head": "base", "base_head": "base",
                    "branch": "showcase", "changes": self.files}
        if tool == "repo_apply_changes":
            import base64
            for change in args["changes"]:
                data = base64.b64decode(change["content"])
                self.files.append({"path": change["path"], "hash": sha(data), "size": len(data)})
            self.version += 1
            return {"workspace_version": self.version}
        if tool == "repo_commit":
            commit = {"id": "commit", "actor": "agent:windows", "parents": ["base"], "message": args["message"]}
            self.commits.append(commit)
            if self.lost_commit_reply:
                self.lost_commit_reply = False
                raise Stop("LOST_COMMIT_REPLY")
            return {"commit": commit}
        if tool == "repo_files":
            return {"files": self.files}
        if tool == "repo_log":
            return {"commits": self.commits}
        raise AssertionError(tool)


class ShowcaseTests(unittest.TestCase):
    def setUp(self):
        self.test_root = Path(__file__).resolve().parent / "test-runs"
        self.test_root.mkdir(exist_ok=True)
        self.temp = tempfile.TemporaryDirectory(dir=self.test_root)
        self.root = Path(self.temp.name)
        files = []
        for name, content in [("image.png", b"\x89PNG\r\n\x1a\nTEST"),
                              ("loop.mp4", b"\x00\x00\x00\x10ftypTEST"), ("post.txt", b"Internal showcase")]:
            (self.root / name).write_bytes(content)
            files.append({"path": name, "source_path": name, "sha256": sha(content), "byte_length": len(content)})
        self.plan = {"intent_id": "pilot-1", "project_ref": "pilot", "data_instance_ref": "mac-pilot",
                     "repo_id": "repo", "workspace_id": "workspace", "expected_version": 1,
                     "expected_head": "base", "branch": "showcase", "producer_actor_ref": "agent:windows",
                     "source_root": str(self.root), "files": files, "brain_origin_device": "SYNTHETIC_CLIENT",
                     "brain_source_core": "synthetic-brain-core", "source_ref": {"entry_hash": "source",
                     "origin_device_ref": "SYNTHETIC_CLIENT", "core_id": "synthetic-brain-core",
                     "native_coordinates": {"sessionId": "chat", "twigId": 1, "twigPos": 2}}}
        self.journal = self.root / "state.json"
        self.data, self.brain = Data(), Brain()

    def tearDown(self):
        if not self.root.resolve().is_relative_to(self.test_root.resolve()):
            raise RuntimeError("Test cleanup outside own workspace")
        self.temp.cleanup()

    def execute(self):
        with locked(self.journal):
            return run(self.plan, self.journal, self.data, self.brain)

    def test_one_commit_and_one_link_after_normal_retry(self):
        self.assertEqual(self.execute()["stage"], "LINKED")
        self.execute()
        self.assertEqual((len(self.data.commits), len(self.brain.events)), (1, 1))

    def test_owner_configured_zero_approvals_allows_commit_and_link_without_merge(self):
        self.data.required_approvals = 0
        self.assertEqual(self.execute()["stage"], "LINKED")
        self.assertEqual((len(self.data.commits), len(self.brain.events)), (1, 1))
        # The fake rejects every unknown tool, including all merge/policy changes.

    def test_inaccessible_project_stops_before_mutation(self):
        self.data.visible = False
        with self.assertRaisesRegex(Stop, "REPOSITORY_NOT_ACCESSIBLE"):
            self.execute()
        self.assertEqual((len(self.data.commits), len(self.brain.events)), (0, 0))

    def test_commit_reply_lost_reconciles_without_second_commit(self):
        self.data.lost_commit_reply = True
        with self.assertRaisesRegex(Stop, "LOST_COMMIT_REPLY"):
            self.execute()
        self.assertEqual(json.loads(self.journal.read_text())["stage"], "COMMIT_RESULT_UNKNOWN")
        self.assertEqual(self.execute()["stage"], "LINKED")
        self.assertEqual(len(self.data.commits), 1)

    def test_brain_outage_and_lost_ack_repeat_only_link(self):
        self.brain.offline = True
        with self.assertRaisesRegex(Stop, "BRAIN_OFFLINE"):
            self.execute()
        self.assertEqual(json.loads(self.journal.read_text())["stage"], "LINK_PENDING")
        self.brain.offline, self.brain.lose_reply = False, True
        with self.assertRaisesRegex(Stop, "LOST_BRAIN_REPLY"):
            self.execute()
        self.execute()
        self.assertEqual((len(self.data.commits), len(self.brain.events)), (1, 1))

    def test_unknown_commit_without_evidence_remains_open(self):
        self.data.lost_commit_reply = True
        with self.assertRaises(Stop):
            self.execute()
        self.data.commits.clear()
        with self.assertRaisesRegex(Stop, "COMMIT_RESULT_UNKNOWN"):
            self.execute()
        self.assertEqual(len(self.data.commits), 0)

    def test_corrupted_file_stops_before_data_mutation(self):
        (self.root / "loop.mp4").write_bytes(b"corrupt")
        with self.assertRaisesRegex(Stop, "HASH_OR_LENGTH_MISMATCH"):
            self.execute()
        self.assertEqual(self.data.files, [])

    def test_stale_workspace_is_not_overwritten(self):
        self.data.version = 2
        with self.assertRaisesRegex(Stop, "WORKSPACE_CONFLICT"):
            self.execute()
        self.assertEqual(self.data.files, [])

    def test_denied_access_is_not_treated_as_success(self):
        self.data.denied = True
        with self.assertRaisesRegex(Stop, "HTTP_403"):
            self.execute()
        self.assertFalse(self.journal.exists())

    def test_missing_original_coordinates_remain_pending(self):
        self.plan["source_ref"]["native_coordinates"].pop("twigPos")
        with self.assertRaisesRegex(Stop, "SOURCE_PENDING"):
            self.execute()
        self.assertEqual(self.data.files, [])

    def test_changed_plan_rejected_and_parallel_job_locked(self):
        self.execute()
        self.plan["project_ref"] = "different"
        with self.assertRaisesRegex(Stop, "PLAN_CHANGED"):
            self.execute()
        with locked(self.journal):
            with self.assertRaisesRegex(Stop, "JOB_ALREADY_RUNNING"):
                with locked(self.journal):
                    pass

    def test_traversal_and_extra_files_rejected(self):
        bad = copy.deepcopy(self.plan)
        bad["files"][0]["path"] = "../image.png"
        with self.assertRaisesRegex(Stop, "INVALID_REPOSITORY_PATH"):
            inputs(bad)
        bad = copy.deepcopy(self.plan)
        bad["files"].append(bad["files"][0])
        with self.assertRaisesRegex(Stop, "PILOT_REQUIRES_PNG_MP4_TEXT"):
            inputs(bad)


if __name__ == "__main__":
    unittest.main()
