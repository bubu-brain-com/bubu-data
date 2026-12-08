<?php
/** Native BUBU repository service: no shell, Git binary, package manager or daemon. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/vault.php';
require_once __DIR__ . '/repository-storage.php';
require_once __DIR__ . '/repository-crypto.php';

class RepositoryService
{
    private PDO $db;
    private string $customer;
    private ?array $agent;
    private string $actor;
    private const RIGHTS = ['read', 'write', 'commit', 'branch', 'merge', 'manage'];
    private const MAX_FILES = 2000;
    public function __construct(string $customer, ?array $agent = null)
    {
        if (isset($agent['_oauth_scopes']) && !in_array('mcp', $agent['_oauth_scopes'], true)) {
            throw new DomainException('The mcp OAuth scope is required.', 403);
        }
        $this->db = db();
        $this->customer = $customer;
        $this->agent = $agent;
        $this->actor = $agent ? 'agent:' . $agent['id'] : 'customer:' . $customer;
    }
    /** Owner dashboard only; reports grants without changing or granting access. */
    public function agentAccessOverview(): array
    {
        $this->owner();
        $this->active();
        $rows = $this->query(
            'SELECT g.*, r.name, r.scope_path, r.archived, a.folder FROM repo_grants g JOIN repositories r ON r.id=g.repo_id JOIN agent_tokens a ON a.id=g.agent_id WHERE r.customer_id=? AND a.customer_id=? ORDER BY r.name COLLATE NOCASE',
            [$this->customer, $this->customer],
        )->fetchAll();
        $result = [];
        foreach ($rows as $row) {
            $base = Security::sanitize_path($row['folder']);
            $row['in_scope'] =
                $base !== false &&
                ($base === '/' ||
                    $row['scope_path'] === $base ||
                    str_starts_with($row['scope_path'], $base . '/'));
            $result[$row['agent_id']][] = $row;
        }
        return $result;
    }
    private function query(string $sql, array $params = []): PDOStatement
    {
        $s = $this->db->prepare($sql);
        $s->execute($params);
        return $s;
    }
    private function json($value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }
    private function fail(string $message, int $code = 400): never
    {
        throw new DomainException($message, $code);
    }
    private function text(string $value, int $max = 4000): string
    {
        if (
            !mb_check_encoding($value, 'UTF-8') ||
            strlen($value) > $max ||
            str_contains($value, "\0")
        ) {
            $this->fail('Text is invalid or too long.');
        }
        return $value;
    }
    private function label(string $value, int $max = 100): string
    {
        $this->text($value, $max);
        if (trim($value) === '' || preg_match('/[\x00-\x1f\x7f<>]/u', $value)) {
            $this->fail('Invalid name.');
        }
        return $value;
    }
    public function path(string $path): string
    {
        if (
            $path === '' ||
            strlen($path) > 1024 ||
            !mb_check_encoding($path, 'UTF-8') ||
            preg_match('~[\\\\\x00-\x1f\x7f]~u', $path) ||
            str_starts_with($path, '/') ||
            str_ends_with($path, '/')
        ) {
            $this->fail('Only unambiguous relative project paths are allowed.');
        }
        foreach (explode('/', $path) as $part) {
            if (
                in_array($part, ['', '.', '..'], true) ||
                strtolower($part) === '.git' ||
                strlen($part) > 255
            ) {
                $this->fail('Invalid project path.');
            }
        }
        return $path;
    }
    private function refName(string $name): string
    {
        if (
            !preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$~D', $name) ||
            str_contains($name, '..') ||
            str_contains($name, '//') ||
            str_ends_with($name, '/') ||
            $name === 'HEAD'
        ) {
            $this->fail('Invalid branch or tag name.');
        }
        foreach (explode('/', $name) as $p) {
            if (str_ends_with($p, '.') || str_ends_with($p, '.lock') || str_starts_with($p, '.')) {
                $this->fail('Invalid branch or tag name.');
            }
        }
        return $name;
    }
    private function active(): array
    {
        $c = $this->query('SELECT * FROM customers WHERE id=? AND activated=1', [
            $this->customer,
        ])->fetch();
        if (!$c) {
            $this->fail('No active access.', 403);
        }
        if ($this->agent) {
            $a = $this->query('SELECT * FROM agent_tokens WHERE id=? AND customer_id=?', [
                $this->agent['id'],
                $this->customer,
            ])->fetch();
            if (!$a) {
                $this->fail('Agent access has been removed.', 403);
            }
            $this->agent = array_merge($this->agent, $a);
        }
        return $c;
    }
    private function access(string $id, string $right = 'read', bool $write = false): array
    {
        $this->active();
        $r = $this->query('SELECT * FROM repositories WHERE id=? AND customer_id=?', [
            $id,
            $this->customer,
        ])->fetch();
        if (!$r) {
            $this->fail('Repository not found or access not granted.', 404);
        }
        if ($this->agent) {
            $base = Security::sanitize_path($this->agent['folder']);
            $scope = $r['scope_path'];
            if (
                $base === false ||
                !($base === '/' || $scope === $base || str_starts_with($scope, $base . '/'))
            ) {
                $this->fail('Repository is outside the assigned agent folder.', 403);
            }
            $g = $this->query('SELECT * FROM repo_grants WHERE repo_id=? AND agent_id=?', [
                $id,
                $this->agent['id'],
            ])->fetch();
            if (!$g || empty($g['can_' . $right])) {
                $this->fail('Missing repository permission: ' . $right, 403);
            }
        }
        if ($write && (int) $r['archived'] === 1) {
            $this->fail('Repository is archived.');
        }
        return $r;
    }
    private function owner(): void
    {
        if ($this->agent) {
            $this->fail('Only the account owner can change repository grants.', 403);
        }
    }
    private function commitRow(string $repo, string $id): array
    {
        $r = $this->query('SELECT * FROM repo_commits WHERE repo_id=? AND id=?', [
            $repo,
            $id,
        ])->fetch();
        if (!$r) {
            $this->fail('Version not found.', 404);
        }
        return $r;
    }
    private function manifest(array $commit): array
    {
        return json_decode($commit['manifest'], true, 512, JSON_THROW_ON_ERROR);
    }
    private function branch(string $repo, string $name): array
    {
        $r = $this->query('SELECT * FROM repo_branches WHERE repo_id=? AND name=?', [
            $repo,
            $name,
        ])->fetch();
        if (!$r) {
            $this->fail('Branch not found.', 404);
        }
        return $r;
    }
    private function workspace(string $repo, string $id): array
    {
        $w = $this->query('SELECT * FROM repo_workspaces WHERE id=? AND repo_id=? AND actor=?', [
            $id,
            $repo,
            $this->actor,
        ])->fetch();
        if (!$w) {
            $this->fail('Workspace not found or owned by another agent.', 404);
        }
        return $w;
    }
    private function object(string $repo, string $hash): array
    {
        $r = $this->query('SELECT * FROM repo_objects WHERE repo_id=? AND hash=?', [
            $repo,
            $hash,
        ])->fetch();
        if (!$r) {
            $this->fail('File object is missing.', 500);
        }
        $plain = repository_decrypt($r['bytes']);
        if ($plain === false || !hash_equals($hash, hash('sha256', $plain))) {
            $this->fail('File object could not be read safely.', 500);
        }
        $r['bytes'] = $plain;
        return $r;
    }
    private function quota(int $extra): void
    {
        $limit = (int) $this->active()['storage_limit'];
        $stored = repository_storage_used($this->db, $this->customer);
        $vault = (int) $this->query('SELECT COALESCE(SUM(size),0) FROM files WHERE customer_id=?', [
            $this->customer,
        ])->fetchColumn();
        if ($vault + $stored + large_upload_reserved($this->db, $this->customer)
            + upload_artifact_storage_used($this->db, $this->customer) + max(0, $extra) > $limit) {
            $this->fail('Storage limit reached, including version history.');
        }
    }
    private function addObject(string $repo, string $bytes): string
    {
        if (strlen($bytes) > MAX_FILE_SIZE) {
            $this->fail('File exceeds the configured size limit.');
        }
        $hash = hash('sha256', $bytes);
        if (
            !$this->query('SELECT 1 FROM repo_objects WHERE repo_id=? AND hash=?', [
                $repo,
                $hash,
            ])->fetchColumn()
        ) {
            $this->quota(strlen($bytes));
            $this->query('INSERT INTO repo_objects(repo_id,hash,size,bytes) VALUES(?,?,?,?)', [
                $repo,
                $hash,
                strlen($bytes),
                repository_encrypt($bytes),
            ]);
        }
        return $hash;
    }
    private function validateTree(array $tree): array
    {
        if (count($tree) > self::MAX_FILES) {
            $this->fail('A version can contain at most 2000 files.');
        }
        ksort($tree, SORT_STRING);
        foreach ($tree as $path => $entry) {
            $this->path((string) $path);
            if (
                !is_array($entry) ||
                !preg_match('/^[a-f0-9]{64}$/D', $entry['hash'] ?? '') ||
                !in_array($entry['mode'] ?? '', ['100644', '100755', '120000'], true)
            ) {
                $this->fail('Invalid file object.');
            }
            $parent = Security::parent_path($path);
            while ($parent !== '.') {
                if (isset($tree[$parent])) {
                    $this->fail('A file and a subfolder cannot occupy the same path.');
                }
                $parent = Security::parent_path($parent);
            }
        }
        return $tree;
    }
    private function makeCommit(
        string $repo,
        array $tree,
        array $parents,
        string $message,
        ?string $name = null,
        ?string $email = null,
    ): array {
        $tree = $this->validateTree($tree);
        $message = $this->text($message);
        if (trim($message) === '') {
            $this->fail('A commit message is required.');
        }
        $customer = $this->active();
        $name = $this->label($name ?? ($this->agent['name'] ?? $customer['email']), 200);
        $email = $email ?? $customer['email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[<>\r\n]/', $email)) {
            $this->fail('Invalid author email address.');
        }
        foreach ($parents as $parent) {
            $this->commitRow($repo, $parent);
        }
        $created = time();
        $payload = [
            'repo' => $repo,
            'parents' => array_values($parents),
            'tree' => $tree,
            'author_name' => $name,
            'author_email' => $email,
            'actor' => $this->actor,
            'message' => $message,
            'created' => $created,
        ];
        $id = hash('sha256', $this->json($payload));
        if (
            (int) $this->query('SELECT COUNT(*) FROM repo_commits WHERE repo_id=?', [
                $repo,
            ])->fetchColumn() >= 10000
        ) {
            $this->fail('A repository can contain at most 10000 commits.');
        }
        $this->quota(strlen($this->json($tree)) + strlen($message));
        $insert = $this->query(
            'INSERT OR IGNORE INTO repo_commits(repo_id,id,parents,manifest,author_name,author_email,actor,message,created) VALUES(?,?,?,?,?,?,?,?,?)',
            [
                $repo,
                $id,
                $this->json(array_values($parents)),
                $this->json($tree),
                $name,
                $email,
                $this->actor,
                $message,
                $created,
            ],
        );
        if ($insert->rowCount() === 1) {
            $this->referenceTree($repo, $tree, 1);
        }
        return $this->publicCommit($this->commitRow($repo, $id));
    }
    private function publicCommit(array $c): array
    {
        return [
            'id' => $c['id'],
            'parents' => json_decode($c['parents'], true),
            'author_name' => $c['author_name'],
            'author_email' => $c['author_email'],
            'actor' => $c['actor'],
            'message' => $c['message'],
            'created' => (int) $c['created'],
        ];
    }
    private function resolve(string $repo, array $args): array
    {
        $selectors =
            (isset($args['workspace_id']) ? 1 : 0) +
            (isset($args['commit_id']) ? 1 : 0) +
            (isset($args['branch']) ? 1 : 0);
        if ($selectors > 1) {
            $this->fail('Select only one workspace, branch, or commit.');
        }
        if (isset($args['workspace_id'])) {
            $w = $this->workspace($repo, $args['workspace_id']);
            return [json_decode($w['manifest'], true), $w['base_head'], $w];
        }
        $id = $args['commit_id'] ?? $this->branch($repo, $args['branch'] ?? 'main')['head'];
        return [$this->manifest($this->commitRow($repo, $id)), $id, null];
    }
    private function difference(string $repo, array $old, array $new, bool $preview = true): array
    {
        $paths = array_unique(array_merge(array_keys($old), array_keys($new)));
        sort($paths, SORT_STRING);
        $out = [];
        $budget = 131072;
        foreach ($paths as $path) {
            $before = $old[$path] ?? null;
            $after = $new[$path] ?? null;
            if ($before === $after) {
                continue;
            }
            $item = [
                'path' => (string) $path,
                'status' => $before === null ? 'added' : ($after === null ? 'deleted' : 'modified'),
                'before' => $before,
                'after' => $after,
            ];
            if ($preview && count($out) < 20 && $budget > 0) {
                foreach (['old' => $before, 'new' => $after] as $key => $entry) {
                    if (!$entry) {
                        $item[$key . '_text'] = '';
                        continue;
                    }
                    $obj = $this->object($repo, $entry['hash']);
                    $bytes = $obj['bytes'];
                    if (!str_contains($bytes, "\0") && mb_check_encoding($bytes, 'UTF-8')) {
                        $text = mb_strcut($bytes, 0, min(16000, $budget), 'UTF-8');
                        $item[$key . '_text'] = $text;
                        $item[$key . '_truncated'] = strlen($text) < strlen($bytes);
                        $budget -= strlen($text);
                    } else {
                        $item['binary'] = true;
                    }
                }
            }
            $out[] = $item;
        }
        return $out;
    }
    private function saveWorkspace(array $w, array $tree, int $expected): array
    {
        if ((int) $w['version'] !== $expected) {
            $this->fail('The workspace has changed since it was loaded.', 409);
        }
        $tree = $this->validateTree($tree);
        $this->quota(strlen($this->json($tree)) - strlen($w['manifest']));
        $s = $this->query(
            'UPDATE repo_workspaces SET manifest=?,version=version+1,updated=? WHERE id=? AND actor=? AND version=?',
            [$this->json($tree), time(), $w['id'], $this->actor, $expected],
        );
        if ($s->rowCount() !== 1) {
            $this->fail('Workspace conflict.', 409);
        }
        $old = json_decode($w['manifest'], true);
        $this->referenceTree($w['repo_id'], $old, -1);
        $this->referenceTree($w['repo_id'], $tree, 1);
        $this->pruneObjects($w['repo_id']);
        return [
            'workspace_id' => $w['id'],
            'workspace_version' => $expected + 1,
            'base_head' => $w['base_head'],
            'files' => count($tree),
        ];
    }
    private function transaction(callable $fn): array
    {
        $this->db->beginTransaction();
        try {
            $this->query('UPDATE customers SET activated=activated WHERE id=?', [$this->customer]);
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
    public function call(string $tool, array $a): array
    {
        require_once __DIR__ . '/repository-tools.php';
        RepositoryTools::validate($tool, $a);
        $read = in_array(
            $tool,
            [
                'repo_list',
                'repo_branches',
                'repo_workspaces',
                'repo_files',
                'repo_read_file',
                'repo_download',
                'repo_status',
                'repo_diff',
                'repo_log',
                'repo_requests',
                'repo_request_get',
                'repo_grants',
                'repo_export',
                'repo_merge_preview',
            ],
            true,
        );
        $run = function () use ($tool, $a) {
            $result = $this->dispatch($tool, $a);
            if (
                !in_array(
                    $tool,
                    [
                        'repo_list',
                        'repo_read_file',
                        'repo_files',
                        'repo_diff',
                        'repo_status',
                        'repo_log',
                        'repo_requests',
                        'repo_branches',
                        'repo_workspaces',
                        'repo_request_get',
                        'repo_grants',
                        'repo_export',
                        'repo_download',
                        'repo_merge_preview',
                    ],
                    true,
                )
            ) {
                Audit::log(
                    $this->customer,
                    $this->agent['id'] ?? null,
                    'mcp:' . $tool,
                    $a['repo_id'] ?? ($result['repository']['id'] ?? ''),
                );
            }
            return $result;
        };
        return $read ? $run() : $this->transaction($run);
    }
    private function dispatch(string $tool, array $a): array
    {
        $customer = $this->active();
        if ($tool === 'repo_list') {
            $all = $this->query('SELECT * FROM repositories WHERE customer_id=? ORDER BY name', [
                $this->customer,
            ])->fetchAll();
            $visible = [];
            foreach ($all as $r) {
                try {
                    $this->access($r['id']);
                    $visible[] = $r;
                } catch (DomainException $e) {
                    if ($e->getCode() !== 403) {
                        throw $e;
                    }
                }
            }
            return ['repositories' => $visible];
        }
        if ($tool === 'repo_create') {
            if ($this->agent && empty($this->agent['can_repo_create'])) {
                $this->fail('The agent is not allowed to create repositories.', 403);
            }
            $name = $this->label(trim($a['name']));
            $scope = $this->agent ? $this->agent['folder'] : $a['scope_path'] ?? '/';
            $scope = Security::sanitize_path($scope);
            if ($scope === false || !(new Vault($this->customer))->fmFolderExists($scope)) {
                $this->fail('Invalid assigned Vault folder.');
            }
            if (
                $this->query('SELECT 1 FROM repositories WHERE customer_id=? AND name=?', [
                    $this->customer,
                    $name,
                ])->fetchColumn()
            ) {
                $this->fail('A repository with this name already exists.', 409);
            }
            if (
                (int) $this->query('SELECT COUNT(*) FROM repositories WHERE customer_id=?', [
                    $this->customer,
                ])->fetchColumn() >= 100
            ) {
                $this->fail('An account can contain at most 100 repositories.');
            }
            $id = db_generate_id();
            $this->query(
                'INSERT INTO repositories(id,customer_id,name,scope_path,description,created) VALUES(?,?,?,?,?,?)',
                [$id, $this->customer, $name, $scope, $this->text($a['description'] ?? ''), time()],
            );
            $commit = $this->makeCommit($id, [], [], 'Repository created');
            $this->query('INSERT INTO repo_branches(repo_id,name,head,protected) VALUES(?,?,?,1)', [
                $id,
                'main',
                $commit['id'],
            ]);
            if ($this->agent) {
                $this->query(
                    'INSERT INTO repo_grants(repo_id,agent_id,can_read,can_write,can_commit,can_branch,can_merge,can_manage) VALUES(?,?,1,1,1,1,1,1)',
                    [$id, $this->agent['id']],
                );
            }
            return ['repository' => $this->access($id), 'head' => $commit['id']];
        }
        $repo = $a['repo_id'];
        $r = $this->access($repo);
        if ($tool === 'repo_settings') {
            $this->access($repo, 'manage');
            $name = isset($a['name']) ? $this->label(trim($a['name'])) : $r['name'];
            if (
                $this->query(
                    'SELECT 1 FROM repositories WHERE customer_id=? AND name=? AND id!=?',
                    [$this->customer, $name, $repo],
                )->fetchColumn()
            ) {
                $this->fail('A repository with this name already exists.', 409);
            }
            $this->query(
                'UPDATE repositories SET name=?,description=?,archived=?,required_approvals=? WHERE id=?',
                [
                    $name,
                    $this->text($a['description'] ?? $r['description']),
                    isset($a['archived']) ? ($a['archived'] ? 1 : 0) : (int) $r['archived'],
                    $a['required_approvals'] ?? (int) $r['required_approvals'],
                    $repo,
                ],
            );
            return ['repository' => $this->access($repo)];
        }
        if ($tool === 'repo_delete') {
            $this->owner();
            if (!$r['archived'] || $a['confirm_name'] !== $r['name']) {
                $this->fail('Before deleting, archive the repository and confirm its exact name.');
            }
            $this->query('DELETE FROM repositories WHERE id=? AND customer_id=?', [
                $repo,
                $this->customer,
            ]);
            return ['ok' => true];
        }
        if ($tool === 'repo_grants') {
            $this->owner();
            return [
                'grants' => $this->query(
                    'SELECT g.*,a.name,a.folder FROM repo_grants g JOIN agent_tokens a ON a.id=g.agent_id WHERE g.repo_id=?',
                    [$repo],
                )->fetchAll(),
            ];
        }
        if ($tool === 'repo_grant') {
            $this->owner();
            $agent = $this->query('SELECT * FROM agent_tokens WHERE id=? AND customer_id=?', [
                $a['agent_id'],
                $this->customer,
            ])->fetch();
            if (!$agent) {
                $this->fail('Agent not found.', 404);
            }
            $rights = [];
            foreach (self::RIGHTS as $right) {
                $rights[] = !empty($a['permissions'][$right]) ? 1 : 0;
            }
            if (!$rights[0] && array_sum($rights) > 0) {
                $this->fail('Additional permissions require read access.');
            }
            // Revocation must remain possible after an agent is assigned a different folder.
            if (array_sum($rights) === 0) {
                $this->query('DELETE FROM repo_grants WHERE repo_id=? AND agent_id=?', [
                    $repo,
                    $agent['id'],
                ]);
                return ['ok' => true];
            }
            $base = $agent['folder'];
            if (
                !(
                    $base === '/' ||
                    $r['scope_path'] === $base ||
                    str_starts_with($r['scope_path'], $base . '/')
                )
            ) {
                $this->fail('Repository is outside the agent access scope.');
            }
            $this->query(
                'INSERT INTO repo_grants(repo_id,agent_id,can_read,can_write,can_commit,can_branch,can_merge,can_manage) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(repo_id,agent_id) DO UPDATE SET can_read=excluded.can_read,can_write=excluded.can_write,can_commit=excluded.can_commit,can_branch=excluded.can_branch,can_merge=excluded.can_merge,can_manage=excluded.can_manage',
                array_merge([$repo, $agent['id']], $rights),
            );
            return ['ok' => true];
        }
        if ($tool === 'repo_branches') {
            return [
                'branches' => $this->query(
                    'SELECT name,head,protected FROM repo_branches WHERE repo_id=? ORDER BY name',
                    [$repo],
                )->fetchAll(),
                'tags' => $this->query(
                    'SELECT name,commit_id,created FROM repo_tags WHERE repo_id=? ORDER BY name',
                    [$repo],
                )->fetchAll(),
            ];
        }
        if ($tool === 'repo_branch_create' || $tool === 'repo_tag') {
            $this->access($repo, 'branch', true);
            $name = $this->refName($a['name']);
            $id = $a['commit_id'] ?? $this->branch($repo, $a['from_branch'] ?? 'main')['head'];
            $this->commitRow($repo, $id);
            $table = $tool === 'repo_tag' ? 'repo_tags' : 'repo_branches';
            foreach (
                $this->query("SELECT name FROM $table WHERE repo_id=?", [$repo])->fetchAll(
                    PDO::FETCH_COLUMN,
                )
                as $existing
            ) {
                if (
                    $existing === $name ||
                    str_starts_with($existing, $name . '/') ||
                    str_starts_with($name, $existing . '/')
                ) {
                    $this->fail('Branch or tag name conflicts with an existing reference.', 409);
                }
            }
            if ($tool === 'repo_tag') {
                $this->query(
                    'INSERT INTO repo_tags(repo_id,name,commit_id,created) VALUES(?,?,?,?)',
                    [$repo, $name, $id, time()],
                );
            } else {
                $this->query('INSERT INTO repo_branches(repo_id,name,head) VALUES(?,?,?)', [
                    $repo,
                    $name,
                    $id,
                ]);
            }
            return ['name' => $name, 'head' => $id];
        }
        if ($tool === 'repo_branch_protect') {
            $this->access($repo, 'manage', true);
            $this->branch($repo, $a['branch']);
            $this->query('UPDATE repo_branches SET protected=? WHERE repo_id=? AND name=?', [
                $a['protected'] ? 1 : 0,
                $repo,
                $a['branch'],
            ]);
            return ['ok' => true];
        }
        if ($tool === 'repo_checkout') {
            $this->access($repo, 'write', true);
            $branch = $this->branch($repo, $a['branch'] ?? 'main');
            if (
                (int) $this->query(
                    'SELECT COUNT(*) FROM repo_workspaces WHERE repo_id=? AND actor=?',
                    [$repo, $this->actor],
                )->fetchColumn() >= 20
            ) {
                $this->fail('At most 20 workspaces are allowed per agent and repository.');
            }
            $commit = $this->commitRow($repo, $branch['head']);
            $this->quota(strlen($commit['manifest']));
            $id = db_generate_id();
            $now = time();
            $this->query(
                'INSERT INTO repo_workspaces(id,repo_id,actor,branch,base_head,manifest,created,updated) VALUES(?,?,?,?,?,?,?,?)',
                [
                    $id,
                    $repo,
                    $this->actor,
                    $branch['name'],
                    $branch['head'],
                    $commit['manifest'],
                    $now,
                    $now,
                ],
            );
            $this->referenceTree($repo, $this->manifest($commit), 1);
            return [
                'workspace_id' => $id,
                'branch' => $branch['name'],
                'base_head' => $branch['head'],
                'workspace_version' => 1,
                'files' => count($this->manifest($commit)),
            ];
        }
        if ($tool === 'repo_workspaces') {
            return [
                'workspaces' => $this->query(
                    'SELECT id,branch,base_head,version,updated FROM repo_workspaces WHERE repo_id=? AND actor=? ORDER BY updated DESC',
                    [$repo, $this->actor],
                )->fetchAll(),
            ];
        }
        if ($tool === 'repo_workspace_discard') {
            $this->access($repo, 'write', true);
            $w = $this->workspace($repo, $a['workspace_id']);
            if ((int) $w['version'] !== $a['expected_version']) {
                $this->fail('Workspace conflict.', 409);
            }
            $this->query('DELETE FROM repo_workspaces WHERE id=? AND actor=?', [
                $w['id'],
                $this->actor,
            ]);
            $this->referenceTree($repo, json_decode($w['manifest'], true), -1);
            $this->pruneObjects($repo);
            return ['ok' => true];
        }
        if (
            in_array(
                $tool,
                [
                    'repo_status',
                    'repo_apply_changes',
                    'repo_commit',
                    'repo_restore',
                    'repo_import_vault',
                    'repo_rebase',
                ],
                true,
            )
        ) {
            return $this->workspaceOperation($tool, $repo, $a);
        }
        if ($tool === 'repo_files') {
            [$tree, $id, $w] = $this->resolve($repo, $a);
            $prefix = $a['prefix'] ?? '';
            if ($prefix !== '') {
                $this->path($prefix);
            }
            $files = [];
            foreach ($tree as $path => $entry) {
                if ($prefix === '' || $path === $prefix || str_starts_with($path, $prefix . '/')) {
                    $o = $this->query('SELECT size FROM repo_objects WHERE repo_id=? AND hash=?', [
                        $repo,
                        $entry['hash'],
                    ])->fetch();
                    if (!$o) {
                        $this->fail('File object is missing.', 500);
                    }
                    $files[] = [
                        'path' => (string) $path,
                        'hash' => $entry['hash'],
                        'mode' => $entry['mode'],
                        'size' => (int) $o['size'],
                    ];
                }
            }
            return [
                'commit_id' => $id,
                'workspace_version' => $w ? (int) $w['version'] : null,
                'files' => $files,
            ];
        }
        if ($tool === 'repo_read_file' || $tool === 'repo_download') {
            [$tree, $id, $w] = $this->resolve($repo, $a);
            $path = $this->path($a['path']);
            if (!isset($tree[$path])) {
                $this->fail('File not found.', 404);
            }
            $o = $this->object($repo, $tree[$path]['hash']);
            if ($tool === 'repo_download') {
                return $this->downloadLink($repo, ['hash' => $o['hash'], 'path' => $path]);
            }
            if ($o['size'] > 1048576) {
                $this->fail('File exceeds 1 MiB. Use repo_download.');
            }
            $encoding = $a['encoding'] ?? 'text';
            if (
                $encoding === 'text' &&
                (str_contains($o['bytes'], "\0") || !mb_check_encoding($o['bytes'], 'UTF-8'))
            ) {
                $this->fail('Binary file. Use encoding=base64 or repo_download.');
            }
            return [
                'path' => $path,
                'hash' => $o['hash'],
                'mode' => $tree[$path]['mode'],
                'size' => (int) $o['size'],
                'encoding' => $encoding,
                'content' => $encoding === 'base64' ? base64_encode($o['bytes']) : $o['bytes'],
                'commit_id' => $id,
                'workspace_version' => $w ? (int) $w['version'] : null,
            ];
        }
        if ($tool === 'repo_diff') {
            if (isset($a['workspace_id'])) {
                $w = $this->workspace($repo, $a['workspace_id']);
                $old = $this->manifest($this->commitRow($repo, $w['base_head']));
                $new = json_decode($w['manifest'], true);
            } else {
                if (!isset($a['from_commit'], $a['to_commit'])) {
                    $this->fail('Specify two versions or one workspace.');
                }
                $old = $this->manifest($this->commitRow($repo, $a['from_commit']));
                $new = $this->manifest($this->commitRow($repo, $a['to_commit']));
            }
            return ['changes' => $this->difference($repo, $old, $new)];
        }
        if ($tool === 'repo_log') {
            $start = $a['commit_id'] ?? $this->branch($repo, $a['branch'] ?? 'main')['head'];
            $queue = [$start];
            $seen = [];
            $out = [];
            $limit = $a['limit'] ?? 50;
            $offset = $a['offset'] ?? 0;
            $skipped = 0;
            while ($queue && count($out) < $limit) {
                $id = array_shift($queue);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $c = $this->commitRow($repo, $id);
                if ($skipped++ >= $offset) {
                    $out[] = $this->publicCommit($c);
                }
                foreach (json_decode($c['parents'], true) as $parent) {
                    $queue[] = $parent;
                }
            }
            return [
                'commits' => $out,
                'has_more' => (bool) array_filter($queue, fn($id) => !isset($seen[$id])),
                'next_offset' => $offset + count($out),
                'start_commit' => $start,
            ];
        }
        if ($tool === 'repo_export') {
            $this->exportPlan($repo);
            return $this->downloadLink($repo, ['export' => true]) + [
                'format' => 'git-fast-import-v1',
            ];
        }
        return $this->requestOperation($tool, $repo, $a);
    }
    private function workspaceOperation(string $tool, string $repo, array $a): array
    {
        $w = $this->workspace($repo, $a['workspace_id']);
        $tree = json_decode($w['manifest'], true);
        $base = $this->commitRow($repo, $w['base_head']);
        if ($tool === 'repo_status') {
            return [
                'workspace_id' => $w['id'],
                'branch' => $w['branch'],
                'base_head' => $w['base_head'],
                'current_head' => $this->branch($repo, $w['branch'])['head'],
                'workspace_version' => (int) $w['version'],
                'changes' => $this->difference($repo, $this->manifest($base), $tree, false),
            ];
        }
        $this->access($repo, $tool === 'repo_commit' ? 'commit' : 'write', true);
        if ((int) $w['version'] !== $a['expected_version']) {
            $this->fail('The workspace has changed since it was loaded.', 409);
        }
        if ($tool === 'repo_restore') {
            return $this->saveWorkspace(
                $w,
                $this->manifest($this->commitRow($repo, $a['commit_id'])),
                $a['expected_version'],
            );
        }
        if ($tool === 'repo_rebase') {
            $head = $this->branch($repo, $w['branch'])['head'];
            if ($head !== $a['expected_head']) {
                $this->fail('The branch changed again.', 409);
            }
            $combined = $this->combineTrees(
                $this->manifest($base),
                $tree,
                $this->manifest($this->commitRow($repo, $head)),
                $a['resolutions'] ?? [],
            );
            if ($combined['conflicts']) {
                return [
                    'rebased' => false,
                    'conflicts' => $combined['conflicts'],
                    'current_head' => $head,
                ];
            }
            $result = $this->saveWorkspace($w, $combined['manifest'], $a['expected_version']);
            $this->query('UPDATE repo_workspaces SET base_head=? WHERE id=? AND actor=?', [
                $head,
                $w['id'],
                $this->actor,
            ]);
            return ['rebased' => true, 'base_head' => $head] + $result;
        }
        if ($tool === 'repo_import_vault') {
            $r = $this->access($repo, 'write', true);
            $prefix = $a['prefix'] ?? '';
            if ($prefix !== '') {
                $this->path($prefix);
            }
            $v = new Vault($this->customer);
            $count = 0;
            foreach ($v->listAllFiles() as $file) {
                if ($v->fmInside($file['path'], $r['scope_path'])) {
                    $relative = ltrim(
                        substr(
                            $file['path'],
                            $r['scope_path'] === '/' ? 0 : strlen($r['scope_path']),
                        ),
                        '/',
                    );
                    $relative = ($relative !== '' ? $relative . '/' : '') . $file['name'];
                    $path = ($prefix !== '' ? $prefix . '/' : '') . $relative;
                    $this->path($path);
                    if (isset($tree[$path])) {
                        $this->fail('Import would replace an existing path: ' . $path, 409);
                    }
                    if (count($tree) >= self::MAX_FILES) {
                        $this->fail('A version can contain at most 2000 files.');
                    }
                    $data = $v->getFile($file['id']);
                    if ((int) $data['size'] > MAX_FILE_SIZE) $this->fail('A Vault file exceeds the repository object limit. Download it separately.', 413);
                    $tree[$path] = [
                        'hash' => $this->addObject($repo, FileObjects::bytes($data, MAX_FILE_SIZE)),
                        'mode' => '100644',
                    ];
                    $count++;
                }
            }
            return $this->saveWorkspace($w, $tree, $a['expected_version']) + ['imported' => $count];
        }
        if ($tool === 'repo_apply_changes') {
            foreach ($a['changes'] as $change) {
                $path = $this->path($change['path']);
                $op = $change['op'];
                if ($op === 'put') {
                    $content = $change['content'];
                    if (($change['encoding'] ?? 'text') === 'base64') {
                        $data = base64_decode($content, true);
                        if ($data === false) {
                            $this->fail('Invalid Base64 data.');
                        }
                    } else {
                        $data = $this->text($content, MAX_FILE_SIZE);
                    }
                    $tree[$path] = [
                        'hash' => $this->addObject($repo, $data),
                        'mode' => $change['mode'] ?? ($tree[$path]['mode'] ?? '100644'),
                    ];
                } else {
                    $paths = isset($tree[$path])
                        ? [$path]
                        : array_values(
                            array_filter(
                                array_keys($tree),
                                fn($p) => str_starts_with($p, $path . '/'),
                            ),
                        );
                    if (!$paths) {
                        $this->fail('Source path not found: ' . $path, 404);
                    }
                    if ($op === 'delete') {
                        if (!isset($tree[$path]) && empty($change['recursive'])) {
                            $this->fail('Deleting a folder requires recursive=true.');
                        }
                        foreach ($paths as $p) {
                            unset($tree[$p]);
                        }
                    } else {
                        $dest = $this->path($change['destination']);
                        if ($dest === $path || str_starts_with($dest, $path . '/')) {
                            $this->fail('Invalid destination path.');
                        }
                        $mapped = [];
                        foreach ($paths as $p) {
                            $target = $dest . substr($p, strlen($path));
                            if (isset($tree[$target])) {
                                $this->fail('Destination path already exists: ' . $target, 409);
                            }
                            $mapped[$target] = $tree[$p];
                        }
                        if ($op === 'move') {
                            foreach ($paths as $p) {
                                unset($tree[$p]);
                            };
                        }
                        foreach ($mapped as $target => $entry) {
                            $tree[$target] = $entry;
                        }
                    }
                }
            }
            return $this->saveWorkspace($w, $tree, $a['expected_version']);
        }
        if ($tool === 'repo_commit') {
            $b = $this->branch($repo, $w['branch']);
            if ((int) $b['protected'] === 1) {
                $this->fail('Protected branch. Use a working branch and a change request.', 403);
            }
            if ($b['head'] !== $a['expected_head'] || $w['base_head'] !== $a['expected_head']) {
                $this->fail(
                    'The branch has changed. Rebase your changes onto the current version.',
                    409,
                );
            }
            if ($tree === $this->manifest($base)) {
                $this->fail('There are no changes to commit.');
            }
            $commit = $this->makeCommit(
                $repo,
                $tree,
                [$b['head']],
                $a['message'],
                $a['author_name'] ?? null,
                $a['author_email'] ?? null,
            );
            $updated = $this->query(
                'UPDATE repo_branches SET head=? WHERE repo_id=? AND name=? AND head=?',
                [$commit['id'], $repo, $b['name'], $a['expected_head']],
            );
            if ($updated->rowCount() !== 1) {
                $this->fail('Branch conflict.', 409);
            }
            $this->query(
                'UPDATE repo_workspaces SET base_head=?,version=version+1,updated=? WHERE id=?',
                [$commit['id'], time(), $w['id']],
            );
            return [
                'commit' => $commit,
                'workspace_version' => (int) $w['version'] + 1,
                'base_head' => $commit['id'],
            ];
        }
        $this->fail('Unknown workspace operation.');
    }
    private function requestRow(string $repo, string $id): array
    {
        $r = $this->query('SELECT * FROM repo_requests WHERE repo_id=? AND id=?', [
            $repo,
            $id,
        ])->fetch();
        if (!$r) {
            $this->fail('Change request not found.', 404);
        }
        return $r;
    }
    private function mergeBase(string $repo, string $left, string $right): string
    {
        $graph = [];
        foreach (
            $this->query('SELECT id,parents FROM repo_commits WHERE repo_id=?', [$repo])->fetchAll()
            as $r
        ) {
            $graph[$r['id']] = json_decode($r['parents'], true);
        }
        $walk = function ($id) use ($graph) {
            $seen = [];
            $queue = [$id];
            while ($queue) {
                $next = array_pop($queue);
                if (isset($seen[$next])) {
                    continue;
                }
                $seen[$next] = true;
                foreach ($graph[$next] ?? [] as $p) {
                    $queue[] = $p;
                }
            }
            return $seen;
        };
        $common = array_intersect_key($walk($left), $walk($right));
        $latest = $common;
        foreach (array_keys($common) as $id) {
            foreach ($graph[$id] ?? [] as $p) {
                unset($latest[$p]);
            };
        }
        if (count($latest) !== 1) {
            $this->fail('No unique common ancestor. A manual merge is required.', 409);
        }
        return array_key_first($latest);
    }
    private function mergePlan(string $repo, array $request, array $resolutions = []): array
    {
        $source = $this->branch($repo, $request['source'])['head'];
        $target = $this->branch($repo, $request['target'])['head'];
        if ($source !== $request['source_head'] || $target !== $request['target_head']) {
            $this->fail('The change request is outdated. Refresh it and review it again.', 409);
        }
        $base = $this->mergeBase($repo, $target, $source);
        $combined = $this->combineTrees(
            $this->manifest($this->commitRow($repo, $base)),
            $this->manifest($this->commitRow($repo, $source)),
            $this->manifest($this->commitRow($repo, $target)),
            $resolutions,
        );
        return ['base' => $base, 'source_head' => $source, 'target_head' => $target] + $combined;
    }
    private function combineTrees(array $b, array $s, array $t, array $resolutions = []): array
    {
        $merged = [];
        $conflicts = [];
        $paths = array_unique(array_merge(array_keys($b), array_keys($s), array_keys($t)));
        sort($paths, SORT_STRING);
        foreach ($paths as $path) {
            $old = $b[$path] ?? null;
            $ours = $t[$path] ?? null;
            $theirs = $s[$path] ?? null;
            if ($ours === $theirs) {
                $value = $ours;
            } elseif ($ours === $old) {
                $value = $theirs;
            } elseif ($theirs === $old) {
                $value = $ours;
            } else {
                if (!isset($resolutions[$path])) {
                    $conflicts[] = [
                        'path' => (string) $path,
                        'base' => $old,
                        'target' => $ours,
                        'source' => $theirs,
                    ];
                    continue;
                }
                $value = match ($resolutions[$path]) {
                    'source' => $theirs,
                    'target' => $ours,
                    'delete' => null,
                    default => $this->fail('Invalid conflict resolution.'),
                };
            }
            if ($value !== null) {
                $merged[$path] = $value;
            }
        }
        // Independent additions can conflict structurally (file a versus directory a/b).
        $structural = [];
        foreach (array_keys($merged) as $path) {
            $parent = Security::parent_path((string) $path);
            while ($parent !== '.') {
                if (isset($merged[$parent])) {
                    $structural[(string) $path] = true;
                    $structural[$parent] = true;
                }
                $parent = Security::parent_path($parent);
            }
        }
        foreach (array_keys($structural) as $path) {
            if (!isset($resolutions[$path])) {
                $conflicts[] = [
                    'path' => (string) $path,
                    'base' => $b[$path] ?? null,
                    'target' => $t[$path] ?? null,
                    'source' => $s[$path] ?? null,
                    'structural' => true,
                ];
                continue;
            }
            $value = match ($resolutions[$path]) {
                'source' => $s[$path] ?? null,
                'target' => $t[$path] ?? null,
                'delete' => null,
                default => $this->fail('Invalid conflict resolution.'),
            };
            if ($value === null) {
                unset($merged[$path]);
            } else {
                $merged[$path] = $value;
            }
        }
        if (!$conflicts) {
            $merged = $this->validateTree($merged);
        }
        return ['manifest' => $merged, 'conflicts' => $conflicts];
    }
    private function requestOperation(string $tool, string $repo, array $a): array
    {
        if ($tool === 'repo_requests') {
            return [
                'requests' => $this->query(
                    'SELECT * FROM repo_requests WHERE repo_id=? ORDER BY created DESC,id DESC LIMIT 200',
                    [$repo],
                )->fetchAll(),
            ];
        }
        if ($tool === 'repo_request_create') {
            $this->access($repo, 'write', true);
            if ($a['source'] === $a['target']) {
                $this->fail('Source and target branches must be different.');
            }
            $source = $this->branch($repo, $a['source']);
            $target = $this->branch($repo, $a['target']);
            if ($source['head'] === $target['head']) {
                $this->fail('The branches contain the same version.');
            }
            if (
                (int) $this->query('SELECT COUNT(*) FROM repo_requests WHERE repo_id=?', [
                    $repo,
                ])->fetchColumn() >= 1000
            ) {
                $this->fail('A repository can contain at most 1000 change requests.');
            }
            $this->quota(strlen($a['title']) + strlen($a['body'] ?? ''));
            $id = db_generate_id();
            $this->query(
                'INSERT INTO repo_requests(id,repo_id,source,target,source_head,target_head,title,body,author,created) VALUES(?,?,?,?,?,?,?,?,?,?)',
                [
                    $id,
                    $repo,
                    $source['name'],
                    $target['name'],
                    $source['head'],
                    $target['head'],
                    $this->label($a['title'], 200),
                    $this->text($a['body'] ?? ''),
                    $this->actor,
                    time(),
                ],
            );
            return ['request' => $this->requestRow($repo, $id)];
        }
        $req = $this->requestRow($repo, $a['request_id']);
        if ($tool === 'repo_request_get') {
            $source = $this->branch($repo, $req['source'])['head'];
            $target = $this->branch($repo, $req['target'])['head'];
            return [
                'request' => $req,
                'outdated' => $source !== $req['source_head'] || $target !== $req['target_head'],
                'changes' => $this->difference(
                    $repo,
                    $this->manifest(
                        $this->commitRow(
                            $repo,
                            $this->mergeBase($repo, $req['target_head'], $req['source_head']),
                        ),
                    ),
                    $this->manifest($this->commitRow($repo, $req['source_head'])),
                ),
                'reviews' => $this->query(
                    'SELECT actor,vote,body,source_head,target_head,created FROM repo_reviews WHERE repo_id=? AND request_id=? ORDER BY id',
                    [$repo, $req['id']],
                )->fetchAll(),
            ];
        }
        if ($req['status'] !== 'open') {
            $this->fail('The change request is already closed.', 409);
        }
        if ($tool === 'repo_merge_preview') {
            $plan = $this->mergePlan($repo, $req);
            unset($plan['manifest']);
            return $plan;
        }
        if ($tool === 'repo_review') {
            $this->access($repo, 'read', true);
            if (
                (int) $this->query('SELECT COUNT(*) FROM repo_reviews WHERE request_id=?', [
                    $req['id'],
                ])->fetchColumn() >= 200
            ) {
                $this->fail('A change request can contain at most 200 reviews.');
            }
            if (
                $a['expected_source'] !== $req['source_head'] ||
                $a['expected_target'] !== $req['target_head'] ||
                $this->branch($repo, $req['source'])['head'] !== $a['expected_source'] ||
                $this->branch($repo, $req['target'])['head'] !== $a['expected_target']
            ) {
                $this->fail('The review refers to an outdated version.', 409);
            }
            $this->quota(strlen($a['body'] ?? ''));
            $this->query(
                'INSERT INTO repo_reviews(repo_id,request_id,actor,vote,body,source_head,target_head,created) VALUES(?,?,?,?,?,?,?,?)',
                [
                    $repo,
                    $req['id'],
                    $this->actor,
                    $a['vote'],
                    $this->text($a['body'] ?? ''),
                    $req['source_head'],
                    $req['target_head'],
                    time(),
                ],
            );
            return ['ok' => true];
        }
        if ($tool === 'repo_request_refresh' || $tool === 'repo_request_close') {
            $this->access($repo, 'write', true);
            if ($req['author'] !== $this->actor) {
                $this->access($repo, 'manage', true);
            }
            if ($tool === 'repo_request_close') {
                $this->query("UPDATE repo_requests SET status='closed' WHERE id=?", [$req['id']]);
            } else {
                $this->query('UPDATE repo_requests SET source_head=?,target_head=? WHERE id=?', [
                    $this->branch($repo, $req['source'])['head'],
                    $this->branch($repo, $req['target'])['head'],
                    $req['id'],
                ]);
            }
            return ['request' => $this->requestRow($repo, $req['id'])];
        }
        if ($tool === 'repo_merge') {
            $r = $this->access($repo, 'merge', true);
            if (
                $req['source_head'] !== $a['expected_source'] ||
                $req['target_head'] !== $a['expected_target']
            ) {
                $this->fail('Unexpected source or target version.', 409);
            }
            $plan = $this->mergePlan($repo, $req, $a['resolutions'] ?? []);
            if ($plan['conflicts']) {
                unset($plan['manifest']);
                return ['merged' => false] + $plan;
            }
            $latest = [];
            foreach (
                $this->query(
                    'SELECT * FROM repo_reviews WHERE request_id=? AND source_head=? AND target_head=? ORDER BY id',
                    [$req['id'], $plan['source_head'], $plan['target_head']],
                )->fetchAll()
                as $review
            ) {
                $latest[$review['actor']] = $review;
            }
            $approvals = 0;
            foreach ($latest as $actor => $review) {
                if (!$this->reviewerActive($repo, $actor)) {
                    continue;
                }
                if ($review['vote'] === 'changes') {
                    $this->fail('A current review requests changes.', 409);
                }
                if ($review['vote'] === 'approve' && $actor !== $req['author']) {
                    $approvals++;
                }
            }
            if ($approvals < (int) $r['required_approvals']) {
                $this->fail('Required independent approvals are missing.', 409);
            }
            $commit = $this->makeCommit(
                $repo,
                $plan['manifest'],
                [$plan['target_head'], $plan['source_head']],
                $a['message'] ?? 'Merge: ' . $req['title'],
            );
            $s = $this->query(
                'UPDATE repo_branches SET head=? WHERE repo_id=? AND name=? AND head=?',
                [$commit['id'], $repo, $req['target'], $plan['target_head']],
            );
            if ($s->rowCount() !== 1) {
                $this->fail('Merge conflict. The target branch has changed.', 409);
            }
            $this->query(
                "UPDATE repo_requests SET status='merged',merge_commit=? WHERE id=? AND status='open'",
                [$commit['id'], $req['id']],
            );
            return ['merged' => true, 'commit' => $commit];
        }
        $this->fail('Unknown repository operation.');
    }
    private function reviewerActive(string $repo, string $actor): bool
    {
        if ($actor === 'customer:' . $this->customer) {
            return true;
        }
        if (!str_starts_with($actor, 'agent:')) {
            return false;
        }
        $agent = $this->query('SELECT * FROM agent_tokens WHERE id=? AND customer_id=?', [
            substr($actor, 6),
            $this->customer,
        ])->fetch();
        if (!$agent) {
            return false;
        }
        try {
            (new self($this->customer, $agent))->access($repo);
            return true;
        } catch (DomainException $e) {
            return false;
        }
    }
    private function referenceTree(string $repo, array $tree, int $delta): void
    {
        $hashes = [];
        foreach ($tree as $entry) {
            $hashes[$entry['hash']] = true;
        }
        foreach (array_keys($hashes) as $hash) {
            $this->query('UPDATE repo_objects SET refs=refs+? WHERE repo_id=? AND hash=?', [
                $delta,
                $repo,
                $hash,
            ]);
        }
    }
    private function pruneObjects(string $repo): void
    {
        $this->query('DELETE FROM repo_objects WHERE repo_id=? AND refs=0', [$repo]);
    }
    private function downloadLink(string $repo, array $extra): array
    {
        $payload =
            [
                'customer' => $this->customer,
                'repo' => $repo,
                'agent_id' => $this->agent['id'] ?? null,
                'credential_hash' => $this->agent['_credential_hash'] ?? null,
                'expires' => time() + 900,
            ] + $extra;
        $data = rtrim(strtr(base64_encode($this->json($payload)), '+/', '-_'), '=');
        $token = $data . '.' . hash_hmac('sha256', "bubu-repo-download-v1\n" . $data, APP_SECRET);
        return [
            'url' => BubuApplication::url() . '/repository-download.php?t=' . urlencode($token),
            'expires' => $payload['expires'],
        ];
    }
    public static function verifyDownload(string $token): array
    {
        $parts = explode('.', $token, 2);
        if (
            count($parts) !== 2 ||
            !hash_equals(
                hash_hmac('sha256', "bubu-repo-download-v1\n" . $parts[0], APP_SECRET),
                $parts[1],
            )
        ) {
            throw new DomainException('Invalid download link.', 403);
        }
        $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $data = $raw === false ? null : json_decode($raw, true);
        if (
            !is_array($data) ||
            !is_int($data['expires'] ?? null) ||
            $data['expires'] < time() ||
            $data['expires'] > time() + 3600 ||
            !is_string($data['customer'] ?? null) ||
            !is_string($data['repo'] ?? null)
        ) {
            throw new DomainException('The download link is invalid or has expired.', 403);
        }
        return $data;
    }
    public static function fromDownload(array $data): self
    {
        $db = db();
        $agent = null;
        if ($data['agent_id'] ?? null) {
            $s = $db->prepare('SELECT * FROM agent_tokens WHERE id=? AND customer_id=?');
            $s->execute([$data['agent_id'], $data['customer']]);
            $agent = $s->fetch();
            if (!$agent) {
                throw new DomainException('Agent access has been removed.', 403);
            }
            if ($data['credential_hash'] ?? null) {
                $hash = $data['credential_hash'];
                $valid =
                    hash_equals($agent['token_hash'], $hash) &&
                    !str_starts_with($agent['name'], 'oauth:');
                if (!$valid) {
                    require_once __DIR__ . '/credentials.php';
                    $resolved = agent_for_credential($db, $hash, $agent['id'], $data['customer']);
                    $valid = $resolved !== false;
                    if ($valid) {
                        $agent = $resolved;
                    }
                }
                if (!$valid) {
                    throw new DomainException('Credentials have expired or been revoked.', 403);
                }
            }
        }
        $service = new self($data['customer'], $agent);
        $service->access($data['repo']);
        return $service;
    }
    public function downloadObject(string $repo, string $hash): array
    {
        $this->access($repo);
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            $this->fail('Invalid object.');
        }
        return $this->object($repo, $hash);
    }
    public function snapshotArchive(array $args): array
    {
        require_once __DIR__ . '/repository-archive.php';
        RepositoryArchive::validateArguments($args);
        // One read transaction keeps workspace manifests and their referenced objects consistent.
        $owned = !$this->db->inTransaction();
        if ($owned) {
            $this->db->beginTransaction();
        }
        $archive = null;
        try {
            $repo = $args['repo_id'];
            $row = $this->access($repo);
            $selector = isset($args['workspace_id'])
                ? ['workspace_id' => $args['workspace_id']]
                : ['commit_id' => $args['commit_id']];
            [$tree, $commit, $workspace] = $this->resolve($repo, $selector);
            if ($workspace && (int) $workspace['version'] !== $args['expected_version']) {
                $this->fail(
                    'The workspace has changed. Refresh the file list and review your selection.',
                    409,
                );
            }
            $tree = $this->validateTree($tree);
            $selected = [];
            if (!empty($args['all'])) {
                $selected = $tree;
            } else {
                foreach ($args['paths'] as $path) {
                    $this->path($path);
                    $found = false;
                    foreach ($tree as $file => $entry) {
                        if (
                            (string) $file === $path ||
                            str_starts_with((string) $file, $path . '/')
                        ) {
                            $selected[$file] = $entry;
                            $found = true;
                        }
                    }
                    if (!$found) {
                        $this->fail('A selected path was not found in the selected version.', 404);
                    }
                };
            }
            if (!$selected) {
                $this->fail('This version contains no files that can be exported.');
            }
            ksort($selected, SORT_STRING);
            $total = 0;
            foreach ($selected as $path => $entry) {
                RepositoryArchive::safePath((string) $path);
                $size = $this->query('SELECT size FROM repo_objects WHERE repo_id=? AND hash=?', [
                    $repo,
                    $entry['hash'],
                ])->fetchColumn();
                if ($size === false) {
                    $this->fail('File object is missing.', 500);
                }
                $total += (int) $size;
                if ($total > RepositoryArchive::MAX_BYTES) {
                    $this->fail(
                        'Selection exceeds 512 MiB. Split it into smaller selections.',
                        413,
                    );
                }
            }
            $archive = RepositoryArchive::build(
                $args['format'],
                $selected,
                fn($entry) => $this->object($repo, $entry['hash']),
            );
            if ($owned) {
                $this->db->commit();
            }
            return $archive + [
                'filename' =>
                    'repository-' .
                    substr($repo, 0, 12) .
                    '-' .
                    substr($commit, 0, 12) .
                    ($workspace ? '-workspace-v' . $workspace['version'] : '') .
                    '.' .
                    $args['format'],
                'format' => $args['format'],
                'commit_id' => $commit,
            ];
        } catch (Throwable $e) {
            if ($owned && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($archive && is_resource($archive['stream'])) {
                fclose($archive['stream']);
            }
            throw $e;
        }
    }
    private function exportPlan(string $repo): array
    {
        $this->access($repo);
        $branches = $this->query(
            'SELECT name,head FROM repo_branches WHERE repo_id=? ORDER BY name',
            [$repo],
        )->fetchAll();
        $tags = $this->query('SELECT name,commit_id FROM repo_tags WHERE repo_id=? ORDER BY name', [
            $repo,
        ])->fetchAll();
        $ordered = [];
        $seen = [];
        $visiting = [];
        $metadata = 0;
        $roots = array_merge(array_column($branches, 'head'), array_column($tags, 'commit_id'));
        foreach ($roots as $root) {
            $stack = [[$root, false]];
            while ($stack) {
                [$id, $expanded] = array_pop($stack);
                if (isset($seen[$id])) {
                    continue;
                }
                if ($expanded) {
                    $ordered[] = $visiting[$id];
                    unset($visiting[$id]);
                    $seen[$id] = true;
                    continue;
                }
                if (isset($visiting[$id])) {
                    $this->fail('Cyclic history.', 500);
                }
                if (count($seen) + count($visiting) >= 10000) {
                    $this->fail('Export history exceeds the limit.');
                }
                $c = $this->commitRow($repo, $id);
                $metadata += strlen($c['manifest']) + strlen($c['message']);
                if ($metadata > 16 * 1024 * 1024) {
                    $this->fail('Export metadata exceeds 16 MiB.');
                }
                $visiting[$id] = $c;
                $stack[] = [$id, true];
                foreach (array_reverse(json_decode($c['parents'], true)) as $parent) {
                    $stack[] = [$parent, false];
                }
            }
        }
        $hashes = [];
        $size = 0;
        foreach ($ordered as $c) {
            $size += strlen($c['manifest']);
            foreach ($this->manifest($c) as $entry) {
                if (!isset($hashes[$entry['hash']])) {
                    $size += (int) $this->query(
                        'SELECT size FROM repo_objects WHERE repo_id=? AND hash=?',
                        [$repo, $entry['hash']],
                    )->fetchColumn();
                    $hashes[$entry['hash']] = true;
                    if ($size > 100 * 1024 * 1024) {
                        $this->fail('Export exceeds 100 MiB.');
                    }
                }
            }
        }
        if ($size > 100 * 1024 * 1024) {
            $this->fail('Export exceeds 100 MiB. Export smaller repositories.');
        }
        return [$ordered, $branches, $tags, array_keys($hashes)];
    }
    public function exportStream(string $repo, callable $write): void
    {
        [$commits, $branches, $tags, $hashes] = $this->exportPlan($repo);
        $marks = [];
        $counter = 0;
        $write("feature done\n# BUBU repository export v1\n");
        foreach ($hashes as $hash) {
            $o = $this->object($repo, $hash);
            $mark = ++$counter;
            $marks['blob:' . $hash] = $mark;
            $write("blob\nmark :$mark\ndata " . $o['size'] . "\n");
            $write($o['bytes']);
            $write("\n");
        }
        foreach ($commits as $c) {
            $mark = ++$counter;
            $marks['commit:' . $c['id']] = $mark;
            $write('# bubu-commit ' . $c['id'] . ' mark :' . $mark . "\n");
            $write(
                "reset refs/bubu-import/staging\n\ncommit refs/bubu-import/staging\nmark :$mark\n",
            );
            $identity =
                $c['author_name'] . ' <' . $c['author_email'] . '> ' . $c['created'] . ' +0000';
            $write(
                'author ' .
                    $identity .
                    "\ncommitter " .
                    $identity .
                    "\ndata " .
                    strlen($c['message']) .
                    "\n" .
                    $c['message'] .
                    "\n",
            );
            foreach (json_decode($c['parents'], true) as $i => $parent) {
                $write(($i === 0 ? 'from' : 'merge') . ' :' . $marks['commit:' . $parent] . "\n");
            }
            $write("deleteall\n");
            foreach ($this->manifest($c) as $path => $entry) {
                $write(
                    'M ' .
                        $entry['mode'] .
                        ' :' .
                        $marks['blob:' . $entry['hash']] .
                        ' ' .
                        $this->json((string) $path) .
                        "\n",
                );
            }
            $write("\n");
        }
        foreach ($branches as $b) {
            $write(
                'reset refs/heads/' .
                    $b['name'] .
                    "\nfrom :" .
                    $marks['commit:' . $b['head']] .
                    "\n\n",
            );
        }
        foreach ($tags as $t) {
            $write(
                'reset refs/tags/' .
                    $t['name'] .
                    "\nfrom :" .
                    $marks['commit:' . $t['commit_id']] .
                    "\n\n",
            );
        }
        $write("reset refs/bubu-import/staging\n\ndone\n");
    }
}
