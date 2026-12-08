const fs=require('fs'),path=require('path'),assert=require('assert');
const {PHP}=require('@php-wasm/universal');
const {loadNodeRuntime,createNodeFsMountHandler}=require('@php-wasm/node');
(async()=>{
 const fixture=path.resolve('tests/v21-fixture');fs.mkdirSync(fixture+'/data',{recursive:true});
 const config=fs.readFileSync('tests/fixtures/config.php','utf8').replace("const MAX_AGENTS = 5;","const MAX_AGENTS = 30;\nconst APP_DOMAIN='example.test';const APP_URL='https://example.test';");fs.writeFileSync(fixture+'/config.php',config);
 const php=new PHP(await loadNodeRuntime('8.3',{emscriptenOptions:{processId:871}}));await php.mount('/app/bubu-data',createNodeFsMountHandler(path.resolve('bubu-data')));await php.mount('/app/private',createNodeFsMountHandler(fixture));
 async function code(body){const r=await php.run({code:'<?php require "/app/bubu-data/bootstrap.php";require "/app/bubu-data/lib/vault.php";'+body});if(r.errors)throw Error(r.errors);if(r.exitCode)throw Error(r.text);return r;}
 const r=await code(`
 $db=db();$db->exec('DELETE FROM customers');
 $db->exec("INSERT INTO customers(id,email,activated,storage_limit,created) VALUES('qa-v21','v21@example.test',1,5368709120,1),('other','other@example.test',1,5368709120,1)");
 $v=new Vault('qa-v21');$o=new Vault('other');$v->createFolder('/','Agent');$v->createFolder('/','Agent-other');$v->createFolder('/','Wild_%');$v->createFolder('/','Wild-XX');$o->createFolder('/','Agent');$o->uploadFile('/Agent','private.txt','OTHER TENANT');
 $a=$v->createAgent('Full agent','/Agent',true,true,true,true);$a=$v->getAgent($a['id']);
 $read=$v->createAgent('Read only','/Agent',true,false,false);$read=$v->getAgent($read['id']);
 $legacy=$v->createAgent('Legacy writer','/Agent',true,true,false);$legacy=$v->getAgent($legacy['id']);
 $tests=[];function ok($value,$name){global $tests;if(!$value)throw new Exception('FAIL: '.$name);$tests[]=$name;}
 function denied($fn,$name){try{$fn();}catch(DomainException $e){ok(true,$name);return;}ok(false,$name);}
 ok((int)$legacy['can_manage']===0,'Existing/default management permission is off');
 $v->fmAgentCall($a,'folders_create',['path'=>'src/components','recursive'=>true]);ok($v->fmFolderExists('/Agent/src/components'),'Create recursive agent folders');
 denied(fn()=>$v->fmAgentCall($legacy,'folders_create',['path'=>'blocked']),'Legacy writer cannot manage folders');
 denied(fn()=>$v->fmAgentCall($read,'files_write_text',['path'=>'bad.txt','content'=>'x']),'Read-only cannot write');
 foreach(['../Agent-other/secret.txt','src/../../outside','/Agent-other/private.txt','src/./hidden',"bad\\0name"] as $bad)denied(fn()=>$v->fmAgentPath($a,$bad,false),'Reject path escape/control: '.bin2hex($bad));
 $f=$v->fmAgentCall($a,'files_write_text',['path'=>'src/components/index.php','content'=>'<?php echo "not executed";']);ok($f['mime']==='text/x-php'||str_contains($f['mime'],'text'),'Store PHP as inert blob');
 $formats=['page.html'=>'<html><script>alert(1)</script></html>','main.css'=>'body{color:red}','app.js'=>'console.log(1);','a.ts'=>'const x: number = 1;','voice.mp3'=>"ID3\\4\\0\\0synthetic",'archive.zip'=>"PK\\3\\4synthetic",'video.mp4'=>"\\0\\0\\0\\x18ftypisomsynthetic",'README.md'=>'# hello','Dockerfile'=>'FROM scratch','.gitignore'=>"*.log\\n",'empty.txt'=>'','opaque.bin'=>"\\0\\xff\\x81"];
 foreach($formats as $name=>$data){$f=$v->fmWrite('/Agent/'.$name,$data,'qa');ok($f['hash']===hash('sha256',$data),'Roundtrip format '.$name);}
 ok(count($v->fmAgentCall($a,'folders_list',['path'=>'/'])['folders'])===1,'List immediate agent folders');
 $text=$v->fmAgentCall($a,'files_read_text',['path'=>'src/components/index.php']);ok(str_contains($text['text'],'not executed'),'Read exact code content');
 denied(fn()=>$v->fmAgentCall($a,'files_write_text',['path'=>'src/components/index.php','content'=>'changed']),'No silent overwrite');
 $v->fmAgentCall($a,'files_write_text',['path'=>'src/components/index.php','content'=>'changed','overwrite'=>true]);
 $v->fmAgentCall($a,'files_copy',['path'=>'src/components/index.php','destination'=>'src/components/copy.php']);
 $v->fmAgentCall($a,'files_move',['path'=>'src/components/copy.php','destination'=>'src/renamed.php']);ok($v->fmFind('/Agent/src','renamed.php')!==false,'Move/rename file');
 $v->fmAgentCall($a,'folders_move',['path'=>'src/components','destination'=>'src/ui']);ok($v->fmFind('/Agent/src/ui','index.php')!==false,'Move folder descendants');
 denied(fn()=>$v->fmAgentCall($a,'folders_move',['path'=>'/','destination'=>'stolen']),'Cannot rename assigned root');
 denied(fn()=>$v->fmAgentCall($a,'folders_delete',['path'=>'/','recursive'=>true]),'Cannot delete assigned root');
 denied(fn()=>$v->fmAgentCall($a,'folders_delete',['path'=>'src']),'Non-empty folder delete needs explicit recursion');
 $v->fmAgentCall($a,'folders_delete',['path'=>'src','recursive'=>true]);ok(!$v->fmFolderExists('/Agent/src'),'Recursive delete descendants');
 $v->uploadFile('/Wild_%','literal.txt','literal');$v->uploadFile('/Wild-XX','keep.txt','keep');$v->renameFolder('/Wild_%','Wild-new');ok($v->fmFind('/Wild-XX','keep.txt')!==false,'Wildcard names cannot affect sibling folders');
 $v->deleteFolder('/Wild-new');ok($v->fmFind('/Wild-XX','keep.txt')!==false,'Recursive delete respects literal prefix');
 ok(count($v->agentListFiles($a))===count($formats),'Scoped listing does not include other tenants/siblings');
 denied(fn()=>$v->fmAgentCall($a,'files_read_text',['path'=>'private.txt']),'No cross-tenant read');
 $db->exec("UPDATE customers SET storage_limit=1 WHERE id='qa-v21'");$before=$v->fmFind('/Agent','README.md');denied(fn()=>$v->fmWrite('/Agent/README.md','larger replacement','qa',true),'Over-quota replacement rejected');$after=$v->fmFind('/Agent','README.md');ok($before['blob_hash']===$after['blob_hash'],'Failed replacement rolls back old content');$db->exec("UPDATE customers SET storage_limit=5368709120 WHERE id='qa-v21'");
 $stmt=$db->prepare('UPDATE agent_tokens SET token_hash=? WHERE id=?');$stmt->execute([Security::hash_token('qa-v21-token'),$a['id']]);
 echo json_encode($tests);
 `);const results=JSON.parse(r.text).map(test=>({test,status:'pass'}));
 async function mcp(body,headers={}){const r=await php.run({scriptPath:'/app/bubu-data/mcp.php',relativeUri:'/mcp.php',method:'POST',protocol:'https',headers:{Host:'example.test','Content-Type':'application/json',Accept:'application/json, text/event-stream',Authorization:'Bearer qa-v21-token',...headers},body:Buffer.from(JSON.stringify(body)),$_SERVER:{HTTPS:'on',REMOTE_ADDR:'127.0.0.99'},usePrimaryPhp:true});assert.equal(r.errors,'');return r;}
 let rpc=await mcp({jsonrpc:'2.0',id:1,method:'tools/list'});assert.equal(rpc.httpStatusCode,200);const tools=JSON.parse(rpc.text).result.tools;assert.equal(tools.length,49);results.push({test:'MCP discovers all 49 tool schemas',status:'pass'});
 for(const t of tools){assert(t.inputSchema.type==='object');}
 rpc=await mcp({jsonrpc:'2.0',id:2,method:'tools/call',params:{name:'files_write_text',arguments:{path:'rpc.txt',content:'RPC text'}}});assert(!JSON.parse(rpc.text).result.isError);rpc=await mcp({jsonrpc:'2.0',id:3,method:'tools/call',params:{name:'files_read_text',arguments:{path:'rpc.txt'}}});assert.equal(JSON.parse(JSON.parse(rpc.text).result.content[0].text).text,'RPC text');results.push({test:'Real MCP write and read UTF-8 content',status:'pass'});
 rpc=await mcp({jsonrpc:'2.0',id:4,method:'tools/call',params:{name:'files_read_text',arguments:{path:'../other'}}});assert(JSON.parse(rpc.text).result.isError);results.push({test:'MCP path violation produces isError instead of server crash',status:'pass'});
 // Render actual PHP pages, including nested empty folders and all common sections.
 fs.mkdirSync('tests/rendered-v21',{recursive:true});
 for(const tab of ['files','folders','agents','account','help']){
 const page=await php.run({code:`<?php $_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_HOST']='example.test';require '/app/bubu-data/bootstrap.php';require '/app/bubu-data/lib/auth.php';Auth::startSession();$_SESSION=['customer_id'=>'qa-v21','csrf_token'=>'qa-csrf'];$_GET=['tab'=>'${tab}','folder'=>'/Agent'];include '/app/bubu-data/dashboard.php';`});assert.equal(page.errors,'');assert.equal(page.httpStatusCode,200);assert(page.text.includes('</html>'));fs.writeFileSync('tests/rendered-v21/'+tab+'.html',page.text);results.push({test:'PHP renders '+tab+' in selected folder',status:'pass'});
 }
 fs.writeFileSync('qa-v21-results.json',JSON.stringify(results,null,2));console.log(JSON.stringify(results));php.exit();
})().catch(e=>{console.error(e);process.exit(1);});
