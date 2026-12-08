const fs=require('fs'),path=require('path'),assert=require('assert');
const {PHP}=require('@php-wasm/universal'),{loadNodeRuntime,createNodeFsMountHandler}=require('@php-wasm/node');
(async()=>{
 const php=new PHP(await loadNodeRuntime('8.3',{emscriptenOptions:{processId:951}}));
 try{
  await php.mount('/app/bubu-data',createNodeFsMountHandler(path.resolve('bubu-data')));
  php.mkdir('/app/private');php.mkdir('/app/private/data');
  php.writeFile('/app/private/config.example.php',fs.readFileSync('private/config.example.php'));
  let r=await php.run({code:"<?php include '/app/private/config.example.php';echo 'UNSAFE START';"});
  assert.equal(r.errors,'');assert.equal(r.httpStatusCode,500);assert(!r.text.includes('UNSAFE START'));
  const hash=(await php.run({code:"<?php echo password_hash('Synthetic-QA-only',PASSWORD_DEFAULT);"})).text;
  const env={BUBU_DATA_DOMAIN:'qa.example.test',BUBU_DATA_APP_SECRET:'ab'.repeat(32),BUBU_DATA_ADMIN_PASSWORD_HASH:hash};
  r=await php.run({env,code:`<?php copy('/app/private/config.example.php','/app/private/config.php');require '/app/bubu-data/bootstrap.php';require '/app/bubu-data/lib/repository.php';$p='synthetic roundtrip';$e=repository_encrypt($p);$db=db();echo json_encode(['url'=>base_url(),'domain'=>APP_DOMAIN,'db'=>DB_PATH,'version'=>$db->query('SELECT MAX(version) FROM schema_version')->fetchColumn(),'decrypt'=>repository_decrypt($e),'password'=>password_verify('Synthetic-QA-only',ADMIN_PASSWORD_HASH),'secure'=>FORCE_SSL,'debug'=>DEBUG]);`});
  assert.equal(r.errors,'');assert.equal(r.exitCode,0);const data=JSON.parse(r.text);
  assert.equal(data.url,'https://qa.example.test');assert.equal(data.db,'/app/private/data/vault.db');assert.equal(Number(data.version),8);assert.equal(data.decrypt,'synthetic roundtrip');assert(data.password&&data.secure&&!data.debug);
  r=await php.run({env,code:`<?php require '/app/private/config.php';$_SERVER['HTTPS']='off';$_SERVER['HTTP_HOST']='attacker.invalid';$_SERVER['REQUEST_URI']='/dashboard.php?tab=repositories';enforce_ssl();echo 'END';`});
  // WASM runs the web SAPI, so redirect must preserve path and ignore the supplied Host.
  assert.equal(r.httpStatusCode,308);assert.equal(r.headers.location[0],'https://qa.example.test/dashboard.php?tab=repositories');assert(!r.text.includes('END'));
  r=await php.run({env,code:`<?php require '/app/private/config.php';$_SERVER['HTTPS']='off';$_SERVER['REQUEST_URI']="/x\r\nInjected: yes";enforce_ssl();`});
  assert.equal(r.headers.location[0],'https://qa.example.test/');
  for(const url of ['http://qa.example.test','https://other.example.test','https://qa.example.test/?secret=x','https://qa.example.test/#fragment','https://user:pass@qa.example.test','https://qa.example.test/other']){
   r=await php.run({env:{...env,BUBU_DATA_URL:url},code:"<?php require '/app/private/config.php';echo 'UNSAFE START';"});assert.equal(r.httpStatusCode,500);assert(!r.text.includes('UNSAFE START'));
  }
  for(const [name,value] of [['BUBU_DATA_APP_SECRET','short'],['BUBU_DATA_ADMIN_PASSWORD_HASH','plaintext-not-a-hash']]){
   r=await php.run({env:{...env,[name]:value,BUBU_DATA_URL:'https://qa.example.test'},code:"<?php require '/app/private/config.php';echo 'UNSAFE START';"});assert.equal(r.httpStatusCode,500);assert(!r.text.includes('UNSAFE START'));
  }
  for(const [name,value]of Object.entries({...env,BUBU_DATA_URL:'https://qa.example.test:19445'}))php.defineConstant(name,value);
  r=await php.run({code:"<?php require '/app/private/config.php';echo base_url();"});assert.equal(r.text,'https://qa.example.test:19445');
  console.log('PASS installation: empty configuration blocked; environment bootstrap, encryption and fixed-host HTTPS work; invalid URL/key/hash rejected; WASM process-environment bridge works');
 }finally{php.exit();}
})().catch(e=>{console.error(e);process.exit(1)});
