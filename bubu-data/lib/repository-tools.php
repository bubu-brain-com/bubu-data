<?php
/** Single source of truth for MCP and authenticated UI API contracts. */
class RepositoryTools
{
    public static function schemas(bool $wire = false): array
    {
        $s = fn($description = '') => [
            'type' => 'string',
            'maxLength' => 4096,
            'description' => $description,
        ];
        $id = ['type' => 'string', 'minLength' => 1, 'maxLength' => 128];
        $ref = ['type' => 'string', 'minLength' => 1, 'maxLength' => 100];
        $int = ['type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647];
        $bool = ['type' => 'boolean'];
        $selector = ['workspace_id' => $id, 'commit_id' => $id, 'branch' => $ref];
        $change = [
            'type' => 'object',
            'properties' => [
                'op' => ['type' => 'string', 'enum' => ['put', 'delete', 'move', 'copy']],
                'path' => $s('Relative path; .git and traversal are forbidden.'),
                'content' => [
                    'type' => 'string',
                    'maxLength' => 4 * (int) ceil(MAX_FILE_SIZE / 3) + 4,
                ],
                'encoding' => ['type' => 'string', 'enum' => ['text', 'base64']],
                'mode' => ['type' => 'string', 'enum' => ['100644', '100755', '120000']],
                'destination' => $s(),
                'recursive' => $bool,
            ],
            'required' => ['op', 'path'],
            'additionalProperties' => false,
        ];
        $rights = [];
        foreach (['read', 'write', 'commit', 'branch', 'merge', 'manage'] as $right) {
            $rights[$right] = $bool;
        }
        $spec = [
            'repo_list' => ['List repositories explicitly accessible to this identity.', [], []],
            'repo_create' => [
                'Create a native BUBU repository. Agent needs can_repo_create; scope is its assigned folder. Main starts protected.',
                ['name' => $ref, 'description' => $s(), 'scope_path' => $s()],
                ['name'],
            ],
            'repo_settings' => [
                'Update repository metadata, archive state or required independent approvals. Requires manage.',
                [
                    'name' => $ref,
                    'description' => $s(),
                    'archived' => $bool,
                    'required_approvals' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 5],
                ],
                [],
            ],
            'repo_grants' => ['Inspect agent grants. Account owner only.', [], []],
            'repo_grant' => [
                'Set explicit repository permissions for an agent. Account owner only. No implicit inherited grant.',
                [
                    'agent_id' => $id,
                    'permissions' => [
                        'type' => 'object',
                        'properties' => $rights,
                        'additionalProperties' => false,
                    ],
                ],
                ['agent_id', 'permissions'],
            ],
            'repo_branches' => ['List branches, their heads/protection and tags.', [], []],
            'repo_branch_create' => [
                'Create an independent branch at a known commit or branch. Requires branch permission.',
                ['name' => $ref, 'commit_id' => $id, 'from_branch' => $ref],
                ['name'],
            ],
            'repo_branch_protect' => [
                'Enable/disable direct-commit protection. Requires manage.',
                ['branch' => $ref, 'protected' => $bool],
                ['branch', 'protected'],
            ],
            'repo_tag' => [
                'Create immutable lightweight tag at a commit. Requires branch permission.',
                ['name' => $ref, 'commit_id' => $id],
                ['name', 'commit_id'],
            ],
            'repo_checkout' => [
                'Create a private workspace from a branch. Remember base_head and workspace_version. Requires write.',
                ['branch' => $ref],
                [],
            ],
            'repo_workspaces' => [
                'List only workspaces belonging to the calling identity.',
                [],
                [],
            ],
            'repo_workspace_discard' => [
                'Discard own workspace and unreferenced staged bytes. Requires write and exact version.',
                ['workspace_id' => $id, 'expected_version' => $int],
                ['workspace_id', 'expected_version'],
            ],
            'repo_files' => [
                'List files at one workspace, immutable commit or branch. Directories are implicit path prefixes.',
                $selector + ['prefix' => $s()],
                [],
            ],
            'repo_read_file' => [
                'Read UTF-8 or base64 content up to 1 MiB. Use repo_download for larger files.',
                $selector + [
                    'path' => $s(),
                    'encoding' => ['type' => 'string', 'enum' => ['text', 'base64']],
                ],
                ['path'],
            ],
            'repo_download' => [
                'Issue a short-lived, permission-checked download URL for an exact file.',
                $selector + ['path' => $s()],
                ['path'],
            ],
            'repo_status' => [
                'Get workspace base/head/version and changed paths without file contents.',
                ['workspace_id' => $id],
                ['workspace_id'],
            ],
            'repo_apply_changes' => [
                'Atomically put/delete/move/copy files or path prefixes in own workspace. Requires write and expected workspace version. Non-empty folder delete needs recursive=true.',
                [
                    'workspace_id' => $id,
                    'expected_version' => $int,
                    'changes' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => 100,
                        'items' => $change,
                    ],
                ],
                ['workspace_id', 'expected_version', 'changes'],
            ],
            'repo_diff' => [
                'Get bounded text previews or binary metadata for two commits or own workspace.',
                ['workspace_id' => $id, 'from_commit' => $id, 'to_commit' => $id],
                [],
            ],
            'repo_commit' => [
                'Commit own changes only if branch and workspace match expected versions. Protected branches require a request/merge.',
                [
                    'workspace_id' => $id,
                    'expected_version' => $int,
                    'expected_head' => $id,
                    'message' => $s(),
                    'author_name' => $s(),
                    'author_email' => $s(),
                ],
                ['workspace_id', 'expected_version', 'expected_head', 'message'],
            ],
            'repo_log' => [
                'Read immutable commit graph, including merge parents.',
                [
                    'branch' => $ref,
                    'commit_id' => $id,
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000],
                ],
                [],
            ],
            'repo_delete' => [
                'Permanently delete archived repository and all history. Account owner only; exact name confirmation required.',
                ['confirm_name' => $s()],
                ['confirm_name'],
            ],
            'repo_rebase' => [
                'Reconcile own staged changes with a new branch head. Requires write, exact workspace version and expected current head. Conflicts remain explicit.',
                [
                    'workspace_id' => $id,
                    'expected_version' => $int,
                    'expected_head' => $id,
                    'resolutions' => [
                        'type' => 'object',
                        'maxProperties' => 2000,
                        'additionalProperties' => [
                            'type' => 'string',
                            'enum' => ['source', 'target', 'delete'],
                        ],
                    ],
                ],
                ['workspace_id', 'expected_version', 'expected_head'],
            ],
            'repo_restore' => [
                'Stage an older snapshot in own workspace; history remains immutable. Commit it as a new version.',
                ['workspace_id' => $id, 'expected_version' => $int, 'commit_id' => $id],
                ['workspace_id', 'expected_version', 'commit_id'],
            ],
            'repo_import_vault' => [
                'Import files from the repository-assigned Vault folder into own workspace. No overwrite; requires write.',
                ['workspace_id' => $id, 'expected_version' => $int, 'prefix' => $s()],
                ['workspace_id', 'expected_version'],
            ],
            'repo_requests' => [
                'List latest change requests with status and pinned heads.',
                [],
                [],
            ],
            'repo_request_create' => [
                'Open a request between different branch heads. Requires write.',
                ['source' => $ref, 'target' => $ref, 'title' => $s(), 'body' => $s()],
                ['source', 'target', 'title'],
            ],
            'repo_request_get' => [
                'Inspect request, pinned diff and reviews.',
                ['request_id' => $id],
                ['request_id'],
            ],
            'repo_request_refresh' => [
                'Refresh pinned heads after source/target advances; old approvals no longer apply. Author or manage.',
                ['request_id' => $id],
                ['request_id'],
            ],
            'repo_request_close' => [
                'Close a request without merging. Author or manage.',
                ['request_id' => $id],
                ['request_id'],
            ],
            'repo_review' => [
                'Review exact source and target heads. Independent approvals exclude request author. Read permission required.',
                [
                    'request_id' => $id,
                    'expected_source' => $id,
                    'expected_target' => $id,
                    'vote' => ['type' => 'string', 'enum' => ['approve', 'changes', 'comment']],
                    'body' => $s(),
                ],
                ['request_id', 'expected_source', 'expected_target', 'vote'],
            ],
            'repo_merge_preview' => [
                'Compute three-way merge base and conflicting paths without modifying data.',
                ['request_id' => $id],
                ['request_id'],
            ],
            'repo_merge' => [
                'Merge pinned heads atomically, preserving both parents. Requires merge permission and configured approvals. Resolve conflicts by source/target/delete choices; never silent overwrite.',
                [
                    'request_id' => $id,
                    'expected_source' => $id,
                    'expected_target' => $id,
                    'message' => $s(),
                    'resolutions' => [
                        'type' => 'object',
                        'maxProperties' => 2000,
                        'additionalProperties' => [
                            'type' => 'string',
                            'enum' => ['source', 'target', 'delete'],
                        ],
                    ],
                ],
                ['request_id', 'expected_source', 'expected_target'],
            ],
            'repo_export' => [
                'Download portable git-fast-import history, branches, tags and file modes. No Git runtime on server required.',
                [],
                [],
            ],
        ];
        $tools = [];
        foreach ($spec as $name => [$description, $props, $required]) {
            if (!in_array($name, ['repo_list', 'repo_create'], true)) {
                $props = ['repo_id' => $id] + $props;
                array_unshift($required, 'repo_id');
            }
            $tools[] = [
                'name' => $name,
                'description' => $description,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $wire && $props === [] ? (object) [] : $props,
                    'required' => $required,
                    'additionalProperties' => false,
                ],
            ];
        }
        return $tools;
    }
    public static function validate(string $name, array $args): void
    {
        foreach (self::schemas() as $tool) {
            if ($tool['name'] === $name) {
                self::check($args, $tool['inputSchema'], 'arguments');
                return;
            }
        }
        throw new DomainException('Unknown repository tool.', 400);
    }
    public static function validateArguments(array $args, array $schema): void
    {
        self::check($args, $schema, 'arguments');
    }
    private static function check($value, array $schema, string $path): void
    {
        $type = $schema['type'];
        $valid = match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value),
            default => false,
        };
        if (!$valid) {
            throw new DomainException('Invalid parameter type: ' . $path, 400);
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw new DomainException('Invalid parameter value: ' . $path, 400);
        }
        if (
            $type === 'string' &&
            (!mb_check_encoding($value, 'UTF-8') ||
                strlen($value) > ($schema['maxLength'] ?? PHP_INT_MAX) ||
                strlen($value) < ($schema['minLength'] ?? 0))
        ) {
            throw new DomainException('Invalid parameter length: ' . $path, 400);
        }
        if (
            $type === 'integer' &&
            ($value < ($schema['minimum'] ?? PHP_INT_MIN) ||
                $value > ($schema['maximum'] ?? PHP_INT_MAX))
        ) {
            throw new DomainException('Parameter outside the allowed range: ' . $path, 400);
        }
        if ($type === 'array') {
            if (
                count($value) < ($schema['minItems'] ?? 0) ||
                count($value) > ($schema['maxItems'] ?? PHP_INT_MAX)
            ) {
                throw new DomainException('Invalid item count: ' . $path, 400);
            }
            foreach ($value as $i => $item) {
                self::check($item, $schema['items'], $path . '.' . $i);
                if (isset($item['op'])) {
                    if ($item['op'] === 'put' && !array_key_exists('content', $item)) {
                        throw new DomainException('Content is required for put.', 400);
                    }
                    if (
                        in_array($item['op'], ['move', 'copy'], true) &&
                        !isset($item['destination'])
                    ) {
                        throw new DomainException('Destination is required.', 400);
                    }
                }
            }
        }
        if ($type === 'object') {
            if (count($value) > ($schema['maxProperties'] ?? 2048)) {
                throw new DomainException('Too many object fields: ' . $path, 400);
            }
            foreach ($schema['required'] ?? [] as $key) {
                if (!array_key_exists($key, $value)) {
                    throw new DomainException('Missing parameter: ' . $path . '.' . $key, 400);
                }
            }
            foreach ($value as $key => $item) {
                if (isset($schema['properties'][$key])) {
                    self::check($item, $schema['properties'][$key], $path . '.' . $key);
                } elseif (is_array($schema['additionalProperties'] ?? false)) {
                    self::check($item, $schema['additionalProperties'], $path . '.' . $key);
                } else {
                    throw new DomainException('Unknown parameter: ' . $path . '.' . $key, 400);
                }
            }
        }
    }
}
