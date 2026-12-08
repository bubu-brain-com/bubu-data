const fs = require('fs');
const http = require('http');
const assert = require('assert');
const harness = require('./repository-harness.cjs');
const { Client } = require('@modelcontextprotocol/sdk/client/index.js');
const { StreamableHTTPClientTransport } = require('@modelcontextprotocol/sdk/client/streamableHttp.js');

(async () => {
    const env = await harness('mcp-all', 996);
    const calls = [];
    const clients = [];
    let server;
    try {
        const ids = JSON.parse((await env.run(`
            $db=db();$db->exec("UPDATE agent_tokens SET can_repo_create=1 WHERE name='Agent A'");
            $q=$db->prepare('UPDATE agent_tokens SET token_hash=? WHERE name=?');
            $q->execute([Security::hash_token('synthetic-mcp-author'),'Agent A']);
            $q->execute([Security::hash_token('synthetic-mcp-reviewer'),'Agent B']);
            (new Vault('owner'))->fmWrite('/Project/source.txt','Vault source bytes','synthetic');
            echo json_encode($db->query("SELECT id,name FROM agent_tokens WHERE name IN ('Agent A','Agent B') ORDER BY name")->fetchAll());
        `)).text);
        let queue = Promise.resolve();
        server = http.createServer(async (req, res) => {
            const body = [];
            for await (const chunk of req) body.push(chunk);
            queue = queue.then(async () => {
                const result = await env.php.run({
                    scriptPath: '/app/bubu-data/mcp.php', relativeUri: '/mcp.php',
                    method: req.method, protocol: 'https',
                    headers: { ...req.headers, Host: 'example.test' },
                    body: req.method === 'POST' ? Buffer.concat(body) : undefined,
                    $_SERVER: { HTTPS: 'on', REMOTE_ADDR: '127.0.0.96' }, usePrimaryPhp: true,
                });
                assert.equal(result.errors, '');
                res.writeHead(result.httpStatusCode, result.headers);
                res.end(result.bytes);
            }).catch(error => { res.writeHead(500); res.end('Synthetic test bridge failure'); console.error(error.message); });
        });
        await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
        const url = new URL(`http://127.0.0.1:${server.address().port}/mcp.php`);
        async function connect(token, name) {
            const client = new Client({ name, version: '1' });
            const transport = new StreamableHTTPClientTransport(url, { requestInit: { headers: { Authorization: 'Bearer ' + token } } });
            await client.connect(transport, { timeout: 5000 });
            clients.push(client);
            return client;
        }
        const author = await connect('synthetic-mcp-author', 'Repository author test');
        const reviewer = await connect('synthetic-mcp-reviewer', 'Independent reviewer test');
        const catalogue = (await author.listTools()).tools;
        const checkContract = require('./mcp-contracts.cjs')(catalogue);
        const advertised = catalogue.filter(tool => tool.name.startsWith('repo_')).map(tool => tool.name).sort();
        assert.equal(advertised.length, 33);
        async function call(name, args, client = author, denied = false) {
            const response = await client.callTool({ name, arguments: args });
            checkContract(name, response);
            const result = JSON.parse(response.content[0].text);
            if (denied) {
                assert.equal(response.isError, true, name + ' must deny an agent');
                assert.equal(result.code, 403, JSON.stringify(result));
            } else assert(!response.isError, name + ': ' + JSON.stringify(result));
            calls.push({ tool: name, outcome: denied ? 'expected-denial' : 'success', status: 'pass' });
            return result;
        }
        assert.deepEqual((await call('repo_list', {})).repositories, []);
        const created = await call('repo_create', { name: 'MCP end-to-end project' });
        const repo = created.repository.id;
        const initial = created.head;
        const base = { repo_id: repo };
        await call('repo_settings', { ...base, description: 'Synthetic MCP integration', required_approvals: 1 });
        await call('repo_grants', base, author, true);
        await call('repo_grant', { ...base, agent_id: ids[1].id, permissions: { read: true } }, author, true);
        await call('repo_delete', { ...base, confirm_name: 'MCP end-to-end project' }, author, true);
        // Account-owner-only grant setup is a fixture, never counted as an MCP success.
        await env.run(`(new RepositoryService('owner'))->call('repo_grant',['repo_id'=>'${repo}','agent_id'=>'${ids[1].id}','permissions'=>['read'=>true]]);`);
        const branches = await call('repo_branches', base);
        assert.equal(Number(branches.branches[0].protected), 1);
        await call('repo_branch_create', { ...base, name: 'feature' });
        await call('repo_branch_protect', { ...base, branch: 'feature', protected: true });
        await call('repo_branch_protect', { ...base, branch: 'feature', protected: false });
        const workspace = await call('repo_checkout', { ...base, branch: 'feature' });
        const ws = { ...base, workspace_id: workspace.workspace_id };
        assert((await call('repo_workspaces', base)).workspaces.some(w => w.id === workspace.workspace_id));
        assert.equal((await call('repo_status', ws)).workspace_version, 1);
        await call('repo_apply_changes', { ...ws, expected_version: 1, changes: [{ op: 'put', path: 'README.md', content: 'Exact MCP bytes' }] });
        assert.equal((await call('repo_files', ws)).files.length, 1);
        assert.equal((await call('repo_read_file', { ...ws, path: 'README.md' })).content, 'Exact MCP bytes');
        assert.equal((await call('repo_diff', ws)).changes.length, 1);
        const download = await call('repo_download', { ...ws, path: 'README.md' });
        assert(download.url.includes('/repository-download.php?t='));
        const first = (await call('repo_commit', { ...ws, expected_version: 2, expected_head: initial, message: 'Actual MCP commit' })).commit;
        assert.deepEqual(first.parents, [initial]);
        await call('repo_tag', { ...base, name: 'snapshot', commit_id: first.id });
        assert((await call('repo_log', { ...base, branch: 'feature' })).commits.some(c => c.id === first.id));
        await call('repo_restore', { ...ws, expected_version: 3, commit_id: initial });
        assert.equal((await call('repo_files', ws)).files.length, 0);
        await call('repo_restore', { ...ws, expected_version: 4, commit_id: first.id });
        const imported = await call('repo_import_vault', { ...ws, expected_version: 5, prefix: 'imported' });
        assert.equal(imported.imported, 1);
        assert.equal((await call('repo_read_file', { ...ws, path: 'imported/source.txt' })).content, 'Vault source bytes');
        const second = (await call('repo_commit', { ...ws, expected_version: 6, expected_head: first.id, message: 'MCP Vault import' })).commit;
        const parallel = await call('repo_checkout', { ...base, branch: 'feature' });
        const stale = await call('repo_checkout', { ...base, branch: 'feature' });
        await call('repo_apply_changes', { ...base, workspace_id: parallel.workspace_id, expected_version: 1, changes: [{ op: 'put', path: 'A.txt', content: 'A' }] });
        const advanced = (await call('repo_commit', { ...base, workspace_id: parallel.workspace_id, expected_version: 2, expected_head: second.id, message: 'Concurrent MCP advance' })).commit;
        await call('repo_apply_changes', { ...base, workspace_id: stale.workspace_id, expected_version: 1, changes: [{ op: 'put', path: 'B.txt', content: 'B' }] });
        assert((await call('repo_rebase', { ...base, workspace_id: stale.workspace_id, expected_version: 2, expected_head: advanced.id })).rebased);
        await call('repo_commit', { ...base, workspace_id: stale.workspace_id, expected_version: 3, expected_head: advanced.id, message: 'Reconciled MCP commit' });
        const disposable = await call('repo_checkout', { ...base, branch: 'feature' });
        await call('repo_workspace_discard', { ...base, workspace_id: disposable.workspace_id, expected_version: 1 });
        const request = (await call('repo_request_create', { ...base, source: 'feature', target: 'main', title: 'MCP independent review' })).request;
        assert((await call('repo_requests', base)).requests.some(r => r.id === request.id));
        const req = { ...base, request_id: request.id };
        assert.equal((await call('repo_request_get', req)).request.id, request.id);
        const refreshed = (await call('repo_request_refresh', req)).request;
        const heads = { ...req, expected_source: refreshed.source_head, expected_target: refreshed.target_head };
        await call('repo_review', { ...heads, vote: 'approve', body: 'Independent MCP review' }, reviewer);
        assert.deepEqual((await call('repo_merge_preview', req)).conflicts, []);
        const merged = await call('repo_merge', heads);
        assert(merged.merged && merged.commit.parents.length === 2);
        await call('repo_branch_create', { ...base, name: 'close-only', from_branch: 'main' });
        const closingWs = await call('repo_checkout', { ...base, branch: 'close-only' });
        await call('repo_apply_changes', { ...base, workspace_id: closingWs.workspace_id, expected_version: 1, changes: [{ op: 'put', path: 'close.txt', content: 'Unmerged' }] });
        await call('repo_commit', { ...base, workspace_id: closingWs.workspace_id, expected_version: 2, expected_head: closingWs.base_head, message: 'Will close without merge' });
        const close = (await call('repo_request_create', { ...base, source: 'close-only', target: 'main', title: 'Close via MCP' })).request;
        assert.equal((await call('repo_request_close', { ...base, request_id: close.id })).request.status, 'closed');
        assert((await call('repo_export', base)).url.includes('/repository-download.php?t='));
        const exercised = [...new Set(calls.map(c => c.tool))].sort();
        assert.deepEqual(exercised, advertised);
        const report = { client: 'Official MCP SDK 1.32.1 / StreamableHTTPClientTransport', transport: 'Real loopback HTTP bridge to actual authenticated PHP MCP endpoint', advertisedTools: advertised, exercisedTools: exercised, uniqueTools: exercised.length, successfulTools: [...new Set(calls.filter(c => c.outcome === 'success').map(c => c.tool))].length, ownerOnlyDenials: calls.filter(c => c.outcome === 'expected-denial').map(c => c.tool), calls };
        fs.writeFileSync('qa-repository-mcp-results.json', JSON.stringify(report, null, 2));
        console.log(JSON.stringify({ uniqueTools: report.uniqueTools, successfulTools: report.successfulTools, ownerOnlyDenials: report.ownerOnlyDenials, calls: calls.length }));
    } finally {
        for (const client of clients) await client.close();
        if (server) { server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
        env.close();
    }
})().catch(error => { console.error(error.stack); process.exit(1); });
