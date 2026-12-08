const vm=require('node:vm'),fs=require('node:fs'),assert=require('node:assert/strict');
const handlers={},deleted=[],writes=[],added=[],cache={addAll:async paths=>added.push(...paths),match:async()=>null,put:async request=>writes.push(request.url)};
const sandbox={URL,Promise,self:{location:{origin:'https://example.test'},skipWaiting:()=>{},clients:{claim:async()=>{}},addEventListener:(name,fn)=>handlers[name]=fn},caches:{keys:async()=>['bubu-data-v1','other-app-cache','bubu-data-static-v2','bubu-data-static-v3','bubu-data-static-v4'],delete:async key=>deleted.push(key),open:async()=>cache},fetch:async()=>({ok:true,type:'basic',clone(){return this;}})};
vm.runInNewContext(fs.readFileSync('bubu-data/sw.js','utf8'),sandbox);
(async()=>{
 let pending;handlers.install({waitUntil:p=>pending=p});await pending;
 assert(added.includes('/manifest.json'));for(const file of added)assert(fs.existsSync('bubu-data'+file),file);
 handlers.activate({waitUntil:p=>pending=p});await pending;
 assert.deepEqual(deleted,['bubu-data-v1','bubu-data-static-v2','bubu-data-static-v3']);
 for(const path of ['/','/index.php','/dashboard.php','/download.php?id=1','/repository-download.php?t=synthetic','/api.php','/oauth.php','/admin.php','/mcp.php','/upload.php?t=synthetic','/vault-archive.php','/repository-archive.php','/audit-download.php','/assets/private.json','/assets/style.css','/assets/ui.js','/manifest.json?private=x']){
  let intercepted=false;handlers.fetch({request:{method:'GET',url:'https://example.test'+path},respondWith:()=>intercepted=true});assert.equal(intercepted,false,path);
 }
 for(const method of ['POST','PUT','HEAD']){let intercepted=false;handlers.fetch({request:{method,url:'https://example.test/manifest.json'},respondWith:()=>intercepted=true});assert.equal(intercepted,false,method);}
 let intercepted=false;handlers.fetch({request:{method:'GET',url:'https://other.example.test/manifest.json'},respondWith:()=>intercepted=true});assert(!intercepted);
 handlers.fetch({request:{method:'GET',url:'https://example.test/assets/brand/icons/sprite.svg'},respondWith:p=>{intercepted=true;pending=p;}});await pending;assert(intercepted);assert.equal(writes.length,1);
 fs.writeFileSync('qa-sw-results.json',JSON.stringify({staticAllowlist:'pass',authenticatedAndDownloadBypass:'pass',legacyCacheMigration:'pass',unrelatedCachePreserved:'pass',crossOriginAndMethodsBypass:'pass'},null,2));
 console.log('Service worker: public assets only; application, uploads and signed URLs bypass cache; older caches removed.');
})().catch(error=>{console.error(error);process.exit(1);});
