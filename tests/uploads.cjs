const fs=require('fs'),assert=require('assert'),crypto=require('crypto'),harness=require('./repository-harness.cjs');
(async()=>{
 const env=await harness('uploads',962),results=[];
 const pass=async(name,fn)=>{try{await fn();results.push({test:name,status:'pass'});}catch(e){results.push({test:name,status:'fail',error:e.message});}};
 const init=await env.run(`$v=new Vault('owner');$v->createFolder('/Project','nested');$write=$v->createAgent('Write only','/Project',false,true,false);$db=db();$s=$db->prepare('UPDATE agent_tokens SET token_hash=? WHERE name=?');$s->execute([Security::hash_token('qa-upload-a'),'Agent A']);$s->execute([Security::hash_token('qa-upload-b'),'Agent B']);$s->execute([Security::hash_token('qa-upload-write'),'Write only']);echo json_encode($write);`);
 const write=JSON.parse(init.text);let seq=0;
 const list=await env.php.run({scriptPath:'/app/bubu-data/mcp.php',method:'POST',protocol:'https',headers:{Host:'example.test','Content-Type':'application/json',Authorization:'Bearer qa-upload-a'},body:Buffer.from(JSON.stringify({jsonrpc:'2.0',id:0,method:'tools/list'})),$_SERVER:{HTTPS:'on',REMOTE_ADDR:'127.0.0.98'},usePrimaryPhp:true});
 const checkContract=require('./mcp-contracts.cjs')(JSON.parse(list.text).result.tools);
 async function rpc(tool,args,token='qa-upload-a'){
  const r=await env.php.run({scriptPath:'/app/bubu-data/mcp.php',relativeUri:'/mcp.php',method:'POST',protocol:'https',headers:{Host:'example.test','Content-Type':'application/json',Authorization:'Bearer '+token},body:Buffer.from(JSON.stringify({jsonrpc:'2.0',id:++seq,method:'tools/call',params:{name:tool,arguments:args}})),$_SERVER:{HTTPS:'on',REMOTE_ADDR:'127.0.0.98'},usePrimaryPhp:true});
  const json=JSON.parse(r.text);if(json.result)checkContract(tool,json.result);return {r,json};
 }
 function data(x){assert.equal(x.r.httpStatusCode,200,x.r.text);assert(!x.json.error&&!x.json.result?.isError,x.r.text);return JSON.parse(x.json.result.content[0].text);}
 async function session(name,bytes,token){return data(await rpc('files_upload_session',{name,size:bytes.length,mime:'application/octet-stream'},token));}
 async function route(url,method,bytes=Buffer.alloc(0),extra={}){
  const u=new URL(url,'https://example.test');const r=await env.php.run({scriptPath:'/app/bubu-data'+u.pathname,relativeUri:u.pathname+u.search,method,protocol:'https',headers:{Host:'example.test','Content-Type':'application/octet-stream','Content-Length':String(bytes.length),...extra},body:method==='PUT'?bytes:undefined,$_SERVER:{HTTPS:'on',CONTENT_LENGTH:String(bytes.length),REMOTE_ADDR:'127.0.0.98'},usePrimaryPhp:true});assert.equal(r.errors,'');return r;
 }
 function header(r,name){return Object.entries(r.headers).find(([k])=>k.toLowerCase()===name.toLowerCase())?.[1]?.[0];}
 const bytes=Buffer.from([0,255,1,128,60,63,112,104,112,32,63,62]);let fileUrl;
 try{
 await pass('Signed upload → PUT → finalize → download preserves exact inert binary bytes',async()=>{
  const s=await session('binary.php',bytes);assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,204);
  const f=data(await rpc('files_upload_finalize',{artifact_id:s.artifact_id}));assert.equal(f.hash,crypto.createHash('sha256').update(bytes).digest('hex'));
  const read=data(await rpc('files_read',{path:'binary.php'}));fileUrl=read.url||read.download_url;assert(fileUrl,JSON.stringify(read));
  const d=await route(fileUrl,'GET');assert.equal(d.httpStatusCode,200);assert.deepEqual(Buffer.from(d.bytes),bytes);assert.equal(header(d,'Content-Type'),'application/octet-stream');assert(header(d,'Content-Disposition').startsWith('attachment;'));assert(header(d,'Content-Security-Policy').includes('sandbox'));assert.equal(Number(header(d,'Content-Length')),bytes.length);
  assert((await rpc('files_upload_finalize',{artifact_id:s.artifact_id})).json.result.isError);
 });
 await pass('Nested upload keeps the requested relative destination instead of flattening',async()=>{
  const s=await session('nested/nested.bin',bytes);assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,204);data(await rpc('files_upload_finalize',{artifact_id:s.artifact_id}));
  const r=await env.run(`$v=new Vault('owner');echo json_encode(['nested'=>(bool)$v->fmFind('/Project/nested','nested.bin'),'flat'=>(bool)$v->fmFind('/Project','nested.bin')]);`);assert.deepEqual(JSON.parse(r.text),{nested:true,flat:false});
 });
 await pass('Write-only credential can upload and finalize without gaining read access',async()=>{
  const s=await session('write-only.bin',bytes,'qa-upload-write');assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,204);data(await rpc('files_upload_finalize',{artifact_id:s.artifact_id},'qa-upload-write'));
  assert((await rpc('files_read',{path:'write-only.bin'},'qa-upload-write')).json.result.isError);
 });
 await pass('A different agent cannot finalize an uploaded artifact; owner can still finalize',async()=>{
  const s=await session('agent-bound.bin',bytes);assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,204);assert((await rpc('files_upload_finalize',{artifact_id:s.artifact_id},'qa-upload-b')).json.result.isError);data(await rpc('files_upload_finalize',{artifact_id:s.artifact_id}));
 });
 await pass('Upload rejects wrong body length, wrong method and token tampering',async()=>{
  const s=await session('length.bin',bytes);assert.equal((await route(s.upload_url,'PUT',bytes.subarray(0,3))).httpStatusCode,413);assert.equal((await route(s.upload_url,'POST',bytes)).httpStatusCode,405);assert.equal((await route(s.upload_url+'changed','PUT',bytes)).httpStatusCode,403);assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,204);assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,409);
 });
 for(const [label,tool,args] of [
  ['non-string name','files_upload_session',{name:[],size:4}],
  ['non-string MIME','files_upload_session',{name:'type.bin',size:4,mime:[]}],
  ['non-integer size','files_upload_session',{name:'type.bin',size:'4'}],
  ['non-string artifact id','files_upload_finalize',{artifact_id:[]}],
  ['unknown upload argument','files_upload_session',{name:'type.bin',size:4,unexpected:true}]
 ])await pass('Malformed upload arguments reject without server error: '+label,async()=>{const x=await rpc(tool,args);assert.equal(x.r.httpStatusCode,200,x.r.text);assert.equal(x.json.error?.code,-32602,x.r.text);});
 for(const name of ['/absolute.bin','../escape.bin','/','nested/../escape.bin'])await pass('Unsafe upload destination rejects: '+name,async()=>{const x=await rpc('files_upload_session',{name,size:4});assert.equal(x.r.httpStatusCode,200);assert(x.json.error||x.json.result?.isError,x.r.text);});
 await pass('Finalized upload URL cannot be used again after the saved file is deleted',async()=>{
  const s=await session('one-use.bin',bytes);assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,204);data(await rpc('files_upload_finalize',{artifact_id:s.artifact_id}));
  const receipt=await env.run(`echo json_encode(db()->query("SELECT size, length(bytes) AS stored_bytes FROM upload_artifacts WHERE id='${s.artifact_id}'")->fetch());`);assert.deepEqual(JSON.parse(receipt.text),{size:0,stored_bytes:0});
  data(await rpc('files_delete',{path:'one-use.bin'}));
  const replay=await route(s.upload_url,'PUT',Buffer.alloc(bytes.length,65));
  const state=await env.run(`echo json_encode(['artifacts'=>(int)db()->query("SELECT COUNT(*) FROM upload_artifacts WHERE id='${s.artifact_id}'")->fetchColumn(),'file'=>(bool)(new Vault('owner'))->fmFind('/Project','one-use.bin')]);`);
  assert.equal(replay.httpStatusCode,409,'Replay status '+replay.httpStatusCode+'; state '+state.text);
  assert((await rpc('files_upload_finalize',{artifact_id:s.artifact_id})).json.result.isError);
 });
 await pass('Expired upload token is denied without storing an artifact',async()=>{
  const r=await env.run(`$agent=db()->query("SELECT * FROM agent_tokens WHERE name='Agent A'")->fetch();$token=Security::make_upload_url('ul_expired',time()-1,$agent,'expired.bin',12);echo json_encode(['url'=>BubuApplication::url().'/upload.php?t='.urlencode($token)]);`);
  assert.equal((await route(JSON.parse(r.text).url,'PUT',bytes)).httpStatusCode,403);
  const state=await env.run(`echo (int)db()->query("SELECT COUNT(*) FROM upload_artifacts WHERE id='ul_expired'")->fetchColumn();`);assert.equal(state.text,'0');
 });
 await pass('Chunked sessions extend the file limit while the legacy raw route stays bounded',async()=>{
  const chunked=data(await rpc('files_upload_session',{name:'chunked.bin',size:5242881}));assert.equal(chunked.protocol,'chunks-v1');assert.equal((await route(chunked.upload_url,'DELETE')).httpStatusCode,200);
  const tooBig=await rpc('files_upload_session',{name:'oversize.bin',size:5368709121});assert(tooBig.json.result.isError);
  const s=await session('oversize-route.bin',bytes);assert.equal((await route(s.upload_url,'PUT',bytes,{'Content-Length':'5242881'})).httpStatusCode,413);
 });
 await pass('Revoked write permission invalidates an already issued upload URL',async()=>{
  const s=await session('revoked.bin',bytes,'qa-upload-write');await env.run(`db()->exec("UPDATE agent_tokens SET can_write=0 WHERE id='${write.id}'");`);assert.equal((await route(s.upload_url,'PUT',bytes)).httpStatusCode,403);
 });
 await pass('Accepted legacy bodies consume quota and a second real body is rejected',async()=>{
  await env.run(`db()->exec("INSERT INTO customers(id,email,activated,storage_limit,created) VALUES('upload-quota','quota@example.test',1,8192,1)");$v=new Vault('upload-quota');$v->createFolder('/','Project');$a=$v->createAgent('Quota writer','/Project',true,true,true);$s=db()->prepare('UPDATE agent_tokens SET token_hash=? WHERE id=?');$s->execute([Security::hash_token('qa-upload-quota'),$a['id']]);`);
  const body=Buffer.alloc(5000,83),a=await session('quota-a.bin',body,'qa-upload-quota'),b=await session('quota-b.bin',body,'qa-upload-quota');
  assert.equal((await route(a.upload_url,'PUT',body)).httpStatusCode,204);
  assert.equal((await route(b.upload_url,'PUT',body)).httpStatusCode,507);
  const state=await env.run(`echo json_encode(['used'=>(new Vault('upload-quota'))->getStorageUsed(),'bodies'=>(int)db()->query("SELECT COUNT(*) FROM upload_artifacts WHERE customer_id='upload-quota'")->fetchColumn()]);`);
  assert.deepEqual(JSON.parse(state.text),{used:5000,bodies:1});
  const wrong=await rpc('files_upload_finalize',{artifact_id:a.artifact_id,sha256:'0'.repeat(64)},'qa-upload-quota');assert(wrong.json.result.isError);
  const retained=await env.run(`echo (int)db()->query("SELECT length(bytes) FROM upload_artifacts WHERE id='${a.artifact_id}'")->fetchColumn();`);assert.equal(retained.text,'5000');
  data(await rpc('files_upload_finalize',{artifact_id:a.artifact_id,sha256:crypto.createHash('sha256').update(body).digest('hex')},'qa-upload-quota'));
  const used=await env.run(`echo (new Vault('upload-quota'))->getStorageUsed();`);assert.equal(used.text,'5000');
  assert.equal((await route(a.upload_url,'PUT',body)).httpStatusCode,409);
 });
 await pass('Quota lowered before publication preserves the body for a later successful retry',async()=>{
  const body=Buffer.alloc(2000,81),a=await session('quota-retry.bin',body,'qa-upload-quota');
  assert.equal((await route(a.upload_url,'PUT',body)).httpStatusCode,204);
  await env.run(`db()->exec("UPDATE customers SET storage_limit=6999 WHERE id='upload-quota'");`);
  assert((await rpc('files_upload_finalize',{artifact_id:a.artifact_id},'qa-upload-quota')).json.result.isError);
  const retained=await env.run(`echo json_encode(['body'=>(int)db()->query("SELECT length(bytes) FROM upload_artifacts WHERE id='${a.artifact_id}'")->fetchColumn(),'used'=>(new Vault('upload-quota'))->getStorageUsed(),'saved'=>(bool)(new Vault('upload-quota'))->fmFind('/Project','quota-retry.bin')]);`);
  assert.deepEqual(JSON.parse(retained.text),{body:2000,used:7000,saved:false});
  await env.run(`db()->exec("UPDATE customers SET storage_limit=7000 WHERE id='upload-quota'");`);
  data(await rpc('files_upload_finalize',{artifact_id:a.artifact_id},'qa-upload-quota'));
  const used=await env.run(`echo (new Vault('upload-quota'))->getStorageUsed();`);assert.equal(used.text,'7000');
 });
 await pass('HEAD and byte ranges preserve exact bytes, lengths and inert response headers',async()=>{
  assert(fileUrl);let r=await route(fileUrl,'HEAD');assert.equal(r.httpStatusCode,200);assert.equal(r.bytes.length,0);assert.equal(Number(header(r,'Content-Length')),bytes.length);
  for(const [range,start,end]of [['bytes=2-5',2,6],['bytes=5-',5,bytes.length],['bytes=-3',bytes.length-3,bytes.length]]){r=await route(fileUrl,'GET',undefined,{Range:range});assert.equal(r.httpStatusCode,206);assert.deepEqual(Buffer.from(r.bytes),bytes.subarray(start,end));assert.equal(header(r,'Content-Range'),`bytes ${start}-${end-1}/${bytes.length}`);assert.equal(Number(header(r,'Content-Length')),end-start);}
  for(const range of ['bytes=99-100','bytes=6-2','bytes=0-1,4-5']){r=await route(fileUrl,'GET',undefined,{Range:range});assert.equal(r.httpStatusCode,416);assert.equal(header(r,'Content-Range'),'bytes */'+bytes.length);}
  r=await route(fileUrl,'GET',undefined,{Range:'bytes=2-5','If-Range':'stale'});assert.equal(r.httpStatusCode,200);assert.deepEqual(Buffer.from(r.bytes),bytes);
 });
 }finally{env.close();}
 fs.writeFileSync('qa-uploads-results.json',JSON.stringify(results,null,2));console.log(JSON.stringify(results));if(results.some(r=>r.status==='fail'))process.exitCode=1;
})().catch(e=>{console.error(e);process.exit(1)});
