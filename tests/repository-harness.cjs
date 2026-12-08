const fs=require('fs'),path=require('path');
const {PHP}=require('@php-wasm/universal');const {loadNodeRuntime,createNodeFsMountHandler}=require('@php-wasm/node');
module.exports=async function(label,pid,sourceRoot='bubu-data'){
 if(!/^[a-z0-9-]+$/.test(label))throw Error('Invalid fixture label');
 const dir=path.resolve('tests/repo-'+label+'-fixture');
 const dataRoot=path.join(dir,'data');fs.mkdirSync(dataRoot,{recursive:true});
 if(fs.lstatSync(dataRoot).isSymbolicLink())throw Error('Fixture data root must not be a link');
 const realRoot=fs.realpathSync(dataRoot);
 for(const name of fs.readdirSync(dataRoot)){
  const target=path.resolve(dataRoot,name);
  if(!target.startsWith(dataRoot+path.sep))throw Error('Fixture cleanup escaped its data root');
  const stat=fs.lstatSync(target);
  if(stat.isSymbolicLink()){fs.unlinkSync(target);continue;}
  const resolved=fs.realpathSync(target);
  if(!resolved.toLowerCase().startsWith(realRoot.toLowerCase()+path.sep))throw Error('Fixture cleanup escaped its real data root');
  fs.rmSync(target,{recursive:stat.isDirectory(),force:true});
 }
 fs.writeFileSync(dir+'/config.php',fs.readFileSync('tests/fixtures/config.php','utf8').replace('const MAX_AGENTS = 5;','const MAX_AGENTS = 30;\nconst APP_DOMAIN="example.test";const APP_URL="https://example.test";'));
 const php=new PHP(await loadNodeRuntime('8.3',{emscriptenOptions:{processId:pid}}));await php.mount('/app/bubu-data',createNodeFsMountHandler(path.resolve(sourceRoot)));await php.mount('/app/private',createNodeFsMountHandler(dir));
 async function run(code){const r=await php.run({code:'<?php require "/app/bubu-data/bootstrap.php";require "/app/bubu-data/lib/repository.php";'+code});if(r.errors||r.exitCode)throw Error(r.errors+' '+r.text);return r;}
 await run(`$db=db();$db->exec("INSERT INTO customers(id,email,activated,storage_limit,created) VALUES('owner','owner@example.test',1,5368709120,1),('other','other@example.test',1,5368709120,1)");$v=new Vault('owner');$v->createFolder('/','Project');$v->createFolder('/','Outside');$v->createAgent('Agent A','/Project',true,true,true,true);$v->createAgent('Agent B','/Project',true,true,true,true);$v->createAgent('Outside','/Outside',true,true,true,true);`);
 return {php,run,dir,close:()=>php.exit()};
};
