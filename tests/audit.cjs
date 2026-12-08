const fs=require('fs'),assert=require('assert'),harness=require('./repository-harness.cjs');
(async()=>{
 const env=await harness('audit',969),results=[];
 const pass=test=>results.push({test,status:'pass'});
 try{
  await env.run(`$q=db()->prepare('INSERT INTO audit_log(customer_id,action,path,timestamp) VALUES(?,?,?,?)');foreach([['owner','repo_save','=FORMULA()',1704067200],['owner','upload','/other',1704067200],['other','repo_save','/SECRET',1704067200]]as $r)$q->execute($r);`);
  async function request(query={},customer='owner',method='GET'){
   const encoded=Buffer.from(JSON.stringify(query)).toString('base64');
   const r=await env.php.run({code:`<?php $_SERVER['REQUEST_METHOD']='${method}';$_SERVER['HTTP_HOST']='example.test';require '/app/bubu-data/bootstrap.php';require '/app/bubu-data/lib/auth.php';Auth::startSession();$_SESSION=${customer?"['customer_id'=>'"+customer+"']":"[]"};date_default_timezone_set('America/New_York');$_GET=json_decode(base64_decode('${encoded}'),true);include '/app/bubu-data/audit-download.php';`});assert.equal(r.errors,'');return r;
  }
  const r=await request({action:'repo_'});assert.equal(r.httpStatusCode,200);assert(r.text.startsWith('Action,Agent,Path,"Time (UTC)"'));assert(r.text.includes('2024-01-01T00:00:00Z'));assert(!r.text.includes('SECRET'));assert(!r.text.includes('/other'));assert(r.text.includes("'=FORMULA()"));
  pass('Actual CSV route has English headers, UTC timestamps independent of server zone, filtered owner data and inert formula cells');
  const header=name=>Object.entries(r.headers).find(([key])=>key.toLowerCase()===name)?.[1]?.[0];assert.equal(Number(header('content-length')),r.bytes.length);assert(header('cache-control').includes('no-store'));assert(header('content-security-policy').includes('sandbox'));pass('Audit export has exact byte length and private inert download headers');
  assert.equal((await request({from:'2026-02-30'})).httpStatusCode,400);assert.equal((await request({},'owner','POST')).httpStatusCode,405);assert.notEqual((await request({},'')).httpStatusCode,200);pass('Invalid dates, write methods and missing authentication cannot export activity');
 }finally{env.close();}
 fs.writeFileSync('qa-audit-results.json',JSON.stringify(results,null,2));console.log(JSON.stringify(results));
})().catch(error=>{console.error(error.stack);process.exit(1)});
