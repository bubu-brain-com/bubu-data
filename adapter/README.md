# Optional test example: connect BUBU DATA with BUBU Brain

This folder contains a small Python example for people who want to try connecting their BUBU DATA installation with BUBU Brain. BUBU DATA works without this example and without Brain.

The example uses three files you provide: one PNG image, one MP4 video and one UTF-8 text file. It saves them as a version in BUBU DATA, then records a reference to that version alongside a reference to an existing Brain entry. For example, you can link files produced from a conversation to the original conversation entry.

`showcase.py` is the program that performs this transfer. It does not generate the files or copy the original conversation into DATA. The saved version belongs to a native BUBU DATA project; running the example does not create a GitHub commit or publish anything.

## How it works

You give the script two local paths: a JSON plan describing the job and a journal file where it saves progress. The script calls the DATA and Brain MCP endpoints named in the plan.

1. **Check the local files.** It checks their paths, file signatures or text encoding, byte lengths and SHA-256 hashes against the plan.
2. **Check the Brain source.** It looks up the original Brain entry by its full hash and compares its session and twig coordinates with the plan. A mirror may provide access to an entry, but it does not become a new original source.
3. **Save a DATA version.** It checks access to the project and confirms that the prepared workspace and branch still match the expected versions. It stages the three files and creates a commit in DATA.
4. **Check the saved files.** It compares the committed file sizes and hashes returned by DATA with the local inputs.
5. **Record the connection in Brain.** It writes a metadata record containing the DATA project, commit, file hashes and original Brain reference. It reads that record back and checks its complete content before reporting `LINKED`.

The files remain in DATA. The Brain record contains references and metadata, not the file bodies or a duplicate of the original conversation.

## Prepare a trial

You need Python 3.10 or later; the script uses only the Python standard library. You also need working DATA and Brain installations with credentials that permit the required MCP calls.

1. **Prepare DATA.** In **Projects**, create or select a project, create an unprotected working branch and open a workspace for the identity that will run the example. Give that identity project read, write and commit rights. Leave the workspace with no pending changes. See [projects and workspaces](../docs/REPOSITORIES.md). Through MCP, `repo_checkout` opens the workspace and `repo_status` returns its current state.
2. **Identify the Brain source.** Look up the actual source entry in Brain. Keep its full `entryHash`, original core and device references, and the returned `sessionId`, `twigId` and `twigPos`.
3. **Prepare the files.** Put one `.png`, one `.mp4` and one `.txt` file under a local source directory. Calculate the SHA-256 and exact byte length of each file. Each must be non-empty and at most 5 MiB. The combined Base64-encoded change request must also fit within the example's 7 MiB limit, so use small files for the trial.
4. **Create a private JSON plan** with the fields below, then make the credentials available to the process through the environment variables named in its connection profiles.

Keep the real plan, source files, credentials and journal outside the source checkout. The script does not create accounts, projects, branches or workspaces for you.

## Plan fields

The plan is one JSON object. Use actual values from your installations; the synthetic IDs in the unit test are not installation settings.

| Field | What to supply |
| --- | --- |
| `intent_id` | A unique name for this job, using 1–80 letters, digits, dots, underscores or hyphens. Keep it unchanged when retrying the same job. |
| `source_root` | Absolute local path to the directory containing your three files. |
| `files` | An array of exactly three objects, one for each file, with the fields described below. |
| `project_ref`, `data_instance_ref` | Your project and DATA installation references, recorded in the Brain version event. |
| `repo_id` | The actual DATA repository ID. |
| `branch`, `workspace_id` | The prepared working branch and the running identity's workspace ID. |
| `expected_version` | The integer `workspace_version` returned by `repo_status`. |
| `expected_head` | The branch's current commit ID. Both `current_head` and the workspace's `base_head` from `repo_status` must match it. |
| `producer_actor_ref` | The DATA actor reference for the authenticated identity. The script checks the commit's recorded actor against it. |
| `brain_source_core`, `brain_origin_device` | The original Brain source's core and device references. |
| `source_ref` | An object containing `core_id`, `origin_device_ref`, `entry_hash` and `native_coordinates`. The coordinates object contains the original `sessionId`, `twigId` and `twigPos`. The core and device must match the two fields above. |
| `data`, `brain` | Separate connection profile objects for the DATA and Brain MCP endpoints. |

Each object in `files` contains:

| Field | What to supply |
| --- | --- |
| `path` | Destination path inside the DATA repository, using forward slashes. The three destination paths must be distinct. |
| `source_path` | Local input path relative to `source_root`. It must resolve inside that directory. |
| `sha256` | SHA-256 hex digest of the local file's exact bytes. |
| `byte_length` | Exact file size in bytes, as an integer. |

Each connection profile contains `url` and may also contain:

- `token_env`: the name of the environment variable holding its Bearer token. Load the token from your protected credential store; do not put it in the plan.
- `ca_file`: a trusted CA bundle path when your installation needs one. Certificate validation remains enabled.
- `arguments`: an object of common tool arguments, such as the Brain installation's required `tenantId`. These are included in each tool call; `tenantId` is also sent as an HTTP header.

Use the actual MCP endpoint URLs. The script accepts HTTPS, or HTTP on `localhost`, `127.0.0.1` or `::1`, and rejects redirects. It does not run an interactive OAuth sign-in or disable certificate checks.

## Run and inspect the result

From this `adapter/` directory, run the following command, replacing both paths with your own private paths:

```text
python showcase.py /private/path/plan.json /private/path/state/job.json
```

On success, the script prints JSON with `stage: "LINKED"`, the DATA `commit_id` and the Brain receipt's `brain_entry_hash`. You can inspect the saved version in DATA's project history and look up the receipt in Brain by its full hash.

The version event initially contains `technical_review: "PENDING"` and `publication: "NOT_APPROVED"`. These are metadata written by this example. The script does not review or merge the version. Any later merge follows the project's server-configured approval policy.

## Retries and the journal

Run the same command with the same plan, files and journal to resume an interrupted job. The journal is locked while running and saved atomically. Keep it: deleting it to force a retry can lose the evidence needed to reconcile an earlier result.

| Journal state | Meaning |
| --- | --- |
| `PREPARED` | The job has not yet recorded a successful staging response. |
| `STAGED` | DATA acknowledged the staged files; no commit result has been recorded yet. |
| `COMMIT_RESULT_UNKNOWN` | A commit may have succeeded. On retry, the script checks DATA history for the matching intent marker, parent and producer before continuing. |
| `LINK_PENDING` | The DATA commit is known; the Brain receipt still needs to be written or confirmed. A retry rechecks the committed files and retries the receipt. |
| `LINKED` | The Brain receipt was read back and matched the expected content. |

A changed plan is rejected. If a staging response was lost, the next run may report a workspace conflict; inspect the DATA workspace before taking further action. The script does not guess which changes belong to the job.

## Try the simulated tests without connecting services

From `adapter/`, run:

```text
python -m unittest -v test_showcase
```

[`test_showcase.py`](test_showcase.py) builds synthetic files and a sample plan, and substitutes simulated DATA and Brain services. These tests exercise validation, conflicts and retries without using real credentials or contacting either installation. They do not establish that your own DATA/Brain connection works. See [testing](../docs/TESTING.md) for the other checks in this repository.
