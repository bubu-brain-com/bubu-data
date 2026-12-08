const assert = require('node:assert/strict');
const fs = require('node:fs');
const { AjvJsonSchemaValidator } = require('@modelcontextprotocol/sdk/validation/ajv');

function contracts(tools) {
    const provider = new AjvJsonSchemaValidator();
    const validators = new Map(tools.map(tool => [tool.name, provider.getValidator(tool.outputSchema)]));
    return (name, result) => {
        assert(validators.has(name), 'Unadvertised tool: ' + name);
        if (result.isError) {
            assert.equal(result.structuredContent, undefined, name + ': errors must not masquerade as success');
            return;
        }
        assert.deepEqual(result.structuredContent, JSON.parse(result.content[0].text), name + ': old and structured results differ');
        const checked = validators.get(name)(result.structuredContent);
        assert(checked.valid, name + ': ' + checked.errorMessage);
    };
}
module.exports = contracts;

async function checkMetadata() {
    const harness = require('./repository-harness.cjs');
    const env = await harness('mcp-metadata', 998);
    try {
        await env.run(`db()->prepare('UPDATE agent_tokens SET token_hash=? WHERE name=?')->execute([Security::hash_token('synthetic-metadata-only'),'Agent A']);`);
        const response = await env.php.run({
            scriptPath: '/app/bubu-data/mcp.php', relativeUri: '/mcp.php', method: 'POST', protocol: 'https',
            headers: { Host: 'example.test', 'Content-Type': 'application/json', Authorization: 'Bearer synthetic-metadata-only' },
            body: Buffer.from(JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/list' })),
            $_SERVER: { HTTPS: 'on', REMOTE_ADDR: '127.0.0.91' }, usePrimaryPhp: true,
        });
        assert.equal(response.httpStatusCode, 200);
        assert.equal(response.errors, '');
        const tools = JSON.parse(response.text).result.tools;
        assert.equal(tools.length, 49);
        assert.equal(new Set(tools.map(tool => tool.name)).size, 49);
        assert.equal(tools.filter(tool => tool.name.startsWith('repo_')).length, 33);
        let parameters = 0;
        function visit(schema) {
            for (const [name, property] of Object.entries(schema.properties || {})) {
                assert(property.description?.trim().length >= 15, 'Undocumented parameter: ' + name);
                parameters++;
                visit(property);
            }
            if (schema.items) visit(schema.items);
        }
        for (const tool of tools) {
            visit(tool.inputSchema);
            assert(tool.description.length > 100 && tool.description.length < 1100, tool.name + ': unhelpful description length');
            for (const name of ['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint']) {
                assert.equal(typeof tool.annotations[name], 'boolean', tool.name + ': missing ' + name);
            }
            assert.equal(tool.annotations.openWorldHint, tool.name === 'files_upload_url');
            assert(!(tool.annotations.readOnlyHint && tool.annotations.destructiveHint), tool.name);
            assert.equal(tool.outputSchema.type, 'object');
            assert(Object.keys(tool.outputSchema.properties).length, tool.name + ': empty output contract');
        }
        const check = contracts(tools);
        check('repo_list', { content: [{ type: 'text', text: '{"repositories":[]}' }], structuredContent: { repositories: [] } });
        assert.throws(() => check('repo_list', { content: [{ type: 'text', text: '{"repositories":false}' }], structuredContent: { repositories: false } }));
        assert.throws(() => check('repo_list', { content: [{ type: 'text', text: '{"repositories":[]}' }], structuredContent: { repositories: [{}] } }));
        const result = { tools: tools.length, topLevelParameters: tools.reduce((n, tool) => n + Object.keys(tool.inputSchema.properties).length, 0), documentedParametersIncludingNested: parameters, outputSchemas: tools.length, annotations: tools.length };
        fs.writeFileSync('qa-mcp-contracts-results.json', JSON.stringify(result, null, 2));
        console.log(JSON.stringify(result));
    } finally {
        env.close();
    }
}

if (require.main === module) checkMetadata().catch(error => { console.error(error.stack); process.exitCode = 1; });
