const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert');
const { PHP } = require('@php-wasm/universal');
const { loadNodeRuntime, createNodeFsMountHandler } = require('@php-wasm/node');
const harness = require('./repository-harness.cjs');

(async () => {
    const env = await harness('upload-maintenance', 1006);
    try {
        const result = await env.php.run({ code: `<?php
require '/app/bubu-data/bootstrap.php';
require '/app/bubu-data/lib/large-uploads.php';
require '/app/bubu-data/lib/operator.php';
$db=db();$service=new LargeUploads('owner');$vault=new Vault('owner');$tests=[];
function verifyMaintenance($name,$condition){global $tests;if(!$condition)throw new Exception('FAIL '.$name);$tests[]=['test'=>$name,'status'=>'pass'];}
function rejectMaintenance($name,$operation,$code){try{$operation();}catch(DomainException $e){verifyMaintenance($name,$e->getCode()===$code);return $e->getMessage();}throw new Exception('NOT REJECTED '.$name);}
function sendMaintenance($service,$id,$bytes,$digest=null){$s=fopen('php://temp','w+b');fwrite($s,$bytes);rewind($s);try{$service->put($id,0,strlen($bytes),$digest??hash('sha256',$bytes),$s);}finally{fclose($s);}}
function seedBudget($operation,$count){global $db;$q=$db->prepare('INSERT INTO mcp_rate_limits(ip,timestamp) VALUES(?,?)');for($i=0;$i<$count;$i++)$q->execute([hash('sha256','large-upload:owner:'.$operation),time()]);}
function clearBudget($operation){global $db;$db->prepare('DELETE FROM mcp_rate_limits WHERE ip=?')->execute([hash('sha256','large-upload:owner:'.$operation)]);}
$bad=$service->start('/Project','bad-digest.bin',3,'application/octet-stream');
rejectMaintenance('Invalid checksum is rejected',fn()=>sendMaintenance($service,$bad['artifact_id'],'abc',str_repeat('0',64)),409);
verifyMaintenance('Rejected body creates no private chunk directory',!is_dir(FileObjects::directory('large-uploads','owner',substr($bad['artifact_id'],3))));
seedBudget('put',512);
rejectMaintenance('PUT budget rejects before storing a part',fn()=>sendMaintenance($service,$bad['artifact_id'],'abc'),429);
verifyMaintenance('Throttled PUT leaves no part metadata',(int)$db->query('SELECT COUNT(*) FROM large_upload_parts')->fetchColumn()===0);
clearBudget('put');sendMaintenance($service,$bad['artifact_id'],'abc');$service->cancel($bad['artifact_id']);
$collision=$service->start('/Project','collision.bin',3,'application/octet-stream');sendMaintenance($service,$collision['artifact_id'],'abc');
$vault->fmWrite('/Project/collision.bin','KEEP','test');
$part=FileObjects::part(FileObjects::directory('large-uploads','owner',substr($collision['artifact_id'],3)),0);file_put_contents($part,'bad');
$message=rejectMaintenance('Changed destination is rejected before chunk hashing',fn()=>$service->complete($collision['artifact_id']),409);
verifyMaintenance('Early rejection reports the destination, not stored hash corruption',$message==='Destination changed or already exists.');
verifyMaintenance('Destination rejection preserves existing bytes',$vault->fmFind('/Project','collision.bin')['blob_hash']===hash('sha256','KEEP'));
$service->cancel($collision['artifact_id']);$vault->deleteFile($vault->fmFind('/Project','collision.bin')['id']);
$limited=$service->start('/Project','complete-budget.bin',3,'application/octet-stream');sendMaintenance($service,$limited['artifact_id'],'abc');
seedBudget('complete:'.$limited['artifact_id'],3);
rejectMaintenance('Full-hash retries have an independent per-upload budget',fn()=>$service->complete($limited['artifact_id']),429);
verifyMaintenance('Throttled completion publishes no file',$vault->fmFind('/Project','complete-budget.bin')===false);
clearBudget('complete:'.$limited['artifact_id']);$done=$service->complete($limited['artifact_id']);
seedBudget('complete',12);$again=$service->complete($limited['artifact_id']);
verifyMaintenance('Completed receipt retries bypass expensive-work budgets',$again['file']['id']===$done['file']['id']);clearBudget('complete');
$expired=$service->start('/Project','expired-inactive.bin',3,'application/octet-stream');sendMaintenance($service,$expired['artifact_id'],'abc');
$db->prepare('UPDATE large_uploads SET expires=? WHERE id=?')->execute([time()-1,$expired['artifact_id']]);
$db->exec("UPDATE customers SET activated=0 WHERE id='owner'");
verifyMaintenance('Trusted maintenance cleans expired inactive accounts without new uploads',LargeUploads::cleanupExpired($db,100)>=1&&!is_dir(FileObjects::directory('large-uploads','owner',substr($expired['artifact_id'],3))));
$db->exec("UPDATE customers SET activated=1 WHERE id='owner'");
$other=new LargeUploads('other');$orphan=$other->start('/','delete-me.bin',3,'application/octet-stream');sendMaintenance($other,$orphan['artifact_id'],'abc');
$badDirectory=DATA_DIR.'/large-uploads/'.FileObjects::customerKey('other').'/tmp';mkdir($badDirectory,0700);
Auth::startSession();$_SESSION['is_admin']=true;
$deleted=operator_action('delete_customer',['customer_id'=>'other']);
verifyMaintenance('Unexpected private child does not turn committed account deletion into failure',!empty($deleted['cleanup_pending'])&&(int)$db->query("SELECT COUNT(*) FROM customers WHERE id='other'")->fetchColumn()===0);
verifyMaintenance('Cleanup continues for valid generated directories',!is_dir(FileObjects::directory('large-uploads','other',substr($orphan['artifact_id'],3))));
verifyMaintenance('Unexpected child is preserved and deferred cleanup is durable',is_dir($badDirectory)&&(int)$db->query("SELECT COUNT(*) FROM file_cleanup_queue WHERE customer_id='other'")->fetchColumn()===1);
rmdir($badDirectory);
$status=$service->start('/Project','status-budget.bin',3,'application/octet-stream');seedBudget('status',240);
parse_str(parse_url($status['upload_url'],PHP_URL_QUERY),$query);
echo json_encode(['tests'=>$tests,'statusToken'=>$query['t']]);
` });
        assert.equal(result.exitCode, 0, result.errors + result.text);
        assert.equal(result.errors.trim(), 'BUBU account storage cleanup is pending; inspect private storage and rerun maintenance.');
        const data = JSON.parse(result.text);
        const tests = data.tests;
        const response = await env.php.run({ code: `<?php
$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_HOST']='example.test';
$_GET=['t'=>'${data.statusToken}'];include '/app/bubu-data/large-upload.php';` });
        assert.equal(response.httpStatusCode, 429, response.text);
        const retry = Object.entries(response.headers).find(([key]) => key.toLowerCase() === 'retry-after');
        assert.equal(String(retry?.[1]), '60');
        tests.push({ test: 'Actual upload status route emits HTTP 429 and Retry-After', status: 'pass' });

        await env.php.mount('/app/tools', createNodeFsMountHandler(path.resolve('tools')));
        const guard = await env.php.run({ code: `<?php $argv=['maintain.php','--limit=100'];include '/app/tools/maintain.php';` });
        assert.equal(guard.httpStatusCode, 404);
        assert.equal(guard.text, '');
        tests.push({ test: 'Maintenance entry point rejects a non-CLI runtime', status: 'pass' });
        const maintenance = await env.php.run({ code: `<?php require '/app/bubu-data/bootstrap.php';require '/app/bubu-data/lib/large-uploads.php';echo json_encode(LargeUploads::maintain(db(),100));` });
        assert.equal(maintenance.exitCode, 0, maintenance.errors + maintenance.text);
        const receipt = JSON.parse(maintenance.text);
        assert.equal(receipt.accounts_cleaned, 1);
        assert.equal(receipt.accounts_pending, 0);
        tests.push({ test: 'Trusted maintenance clears deferred deleted-account storage after remediation', status: 'pass' });

        await env.run(`db()->exec('DROP TABLE file_cleanup_queue');echo 'ready';`);
        const upgraded = new PHP(await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1007 } }));
        try {
            await upgraded.mount('/app/bubu-data', createNodeFsMountHandler(path.resolve('bubu-data')));
            await upgraded.mount('/app/private', createNodeFsMountHandler(env.dir));
            const upgrade = await upgraded.run({ code: `<?php require '/app/bubu-data/bootstrap.php';require '/app/bubu-data/lib/vault.php';$db=db();echo json_encode(['queue'=>(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='file_cleanup_queue'")->fetchColumn(),'version'=>(int)$db->query('SELECT MAX(version) FROM schema_version')->fetchColumn(),'hash'=>(new Vault('owner'))->fmFind('/Project','complete-budget.bin')['blob_hash']]);` });
            assert.equal(upgrade.errors, '');
            assert.deepEqual(JSON.parse(upgrade.text), { queue: 1, version: 8, hash: require('node:crypto').createHash('sha256').update('abc').digest('hex') });
            tests.push({ test: 'Fresh connection upgrades existing schema-8 storage and preserves file bytes', status: 'pass' });
        } finally { upgraded.exit(); }
        fs.writeFileSync('qa-upload-maintenance.json', JSON.stringify(tests, null, 2));
        console.log(JSON.stringify({ cases: tests.length, tests }));
    } finally { env.close(); }
})().catch(error => { console.error(error.stack); process.exit(1); });
