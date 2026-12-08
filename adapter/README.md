# Small Brain/DATA adapter

`showcase.py` handles one already prepared workspace containing exactly one PNG, MP4 and UTF-8 text file. It validates hashes and sizes, stages with the expected workspace version, commits with the expected branch head, verifies remote file hashes and records a version link in the separate Brain service.

Prepare the repository, branch, producer identity and workspace in the DATA interface. Choose the project review policy to suit your workflow. The adapter stages and commits; any later merge still follows the server-configured approval policy. Obtain the actual source record and its original session/twig coordinates from Brain. A mirror is an access location, not a new original source. Supply an installation-specific plan using the fields read in `showcase.py`; `test_showcase.py` shows a fully synthetic example. Keep the real plan, source files, credentials and journal outside the public source checkout.

Each connection profile has `url`, optional `token_env`, optional `ca_file` and optional common tool `arguments`. Supply the credential through the named environment variable from your local protected credential store. Only HTTPS or loopback HTTP is allowed; redirects are rejected. Never disable certificate validation to make a connection work.

The plan supplies intent_id, source_root and three files with path/source_path/sha256/byte_length; project_ref/data_instance_ref/repo_id; branch/workspace_id/expected_version/expected_head/producer_actor_ref; brain_source_core/brain_origin_device/source_ref; and data/brain profiles. source_ref includes core_id, origin_device_ref, entry_hash and native_coordinates with sessionId/twigId/twigPos. Use actual values from the authorized target, not invented or copied sample IDs.

```text
python showcase.py /private/path/plan.json /private/path/state/job.json
```

PREPARED and STAGED refer to workspace progress. COMMIT_RESULT_UNKNOWN reconciles an unacknowledged commit against its marker, parent and producer. LINK_PENDING retries the missing Brain receipt; LINKED means receipt readback succeeded. The journal is locked and atomically saved. Do not delete it to force a retry. If staging succeeded but its acknowledgement was lost, a subsequent workspace conflict remains visible for inspection; the adapter does not guess. The journal and version event contain metadata, not copies of the original conversation.

The version event initially records technical_review=PENDING and publication=NOT_APPROVED. Later review and merge evidence is separate. This adapter does not perform review or authorize publication. Its test suite is described in `../docs/TESTING.md`.
