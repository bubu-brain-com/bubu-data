const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {PHP} = require('@php-wasm/universal');
const {loadNodeRuntime, createNodeFsMountHandler} = require('@php-wasm/node');

(async () => {
  const dir = path.resolve('tests/runtime-render');
  fs.mkdirSync(path.join(dir, 'data'), {recursive:true});
  fs.copyFileSync('tests/fixtures/config.php', path.join(dir,'config.php'));
  fs.mkdirSync('tests/rendered', {recursive:true});
  const php = new PHP(await loadNodeRuntime('8.3', {emscriptenOptions:{processId:732}}));
  await php.mount('/app/bubu-data', createNodeFsMountHandler(path.resolve('bubu-data')));
  await php.mount('/app/private', createNodeFsMountHandler(dir));
  const setup = "require '/app/bubu-data/bootstrap.php';require '/app/bubu-data/lib/db.php';require '/app/bubu-data/lib/auth.php';Auth::startSession();";
  const init = await php.run({code:`<?php ${setup}
    $db=db();$db->exec("INSERT OR IGNORE INTO customers(id,email,activated,storage_limit,created) VALUES('qa-customer','demo@example.test',1,5368709120,1700000000)");
    require '/app/bubu-data/lib/vault.php';$v=new Vault('qa-customer');
    if (!$v->getAllFolders()) {
      $v->createFolder('/','Projects');$v->createFolder('/','Documents');
      $v->uploadFile('/','README.md','A synthetic interface fixture.','customer');
      $v->uploadFile('/Documents','Notes.txt','Synthetic notes.','customer');
      $v->createAgent('Research assistant','/Documents',true,false,false);
    }
    echo 'ready';`});
  assert.equal(init.errors,'');assert.equal(init.text,'ready');
  const cases = [
    ['files','dashboard.php','files',"$_SESSION['customer_id']='qa-customer';"],
    ['projects','dashboard.php','repositories',"$_SESSION['customer_id']='qa-customer';"],
    ['agents','dashboard.php','agents',"$_SESSION['customer_id']='qa-customer';"],
    ['account','dashboard.php','account',"$_SESSION['customer_id']='qa-customer';"],
    ['help','dashboard.php','help',"$_SESSION['customer_id']='qa-customer';"],
    ['login','index.php','', ''],
    ['login-verify','index.php','',"$_SESSION['pending_login']='qa-customer';"],
    ['login-setup','index.php','',"$_SESSION['pending_2fa_setup']='qa-customer';$_SESSION['pending_2fa_email']='demo@example.test';"],
    ['admin-login','admin.php','', ''],
    ['admin','admin.php','',"$_SESSION['is_admin']=true;"],
  ];
  const {Window} = await import('happy-dom');
  const results=[];
  for (const [name,entry,tab,session] of cases) {
    const result = await php.run({code:`<?php $_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_HOST']='example.test';$_SERVER['HTTPS']='on';${setup} $_SESSION=[];${session}$_GET=['tab'=>'${tab}'];$_POST=[];include '/app/bubu-data/${entry}';`});
    assert.equal(result.errors,'', name);assert.equal(result.httpStatusCode,200,name);
    const w=new Window({settings:{enableJavaScriptEvaluation:false,disableJavaScriptFileLoading:true,disableCSSFileLoading:true}});
    w.document.write(result.text);
    w.document.querySelectorAll('script').forEach(node=>node.remove());
    assert.equal(w.document.documentElement.lang,'en-US',name);
    const ids=[...w.document.querySelectorAll('[id]')].map(e=>e.id);
    assert.equal(new Set(ids).size,ids.length, name+' duplicate DOM IDs');
    assert(w.document.querySelector('main h1'),name+' main heading');
    assert(!/Content-Typee/.test(result.text),name+' protocol typo');
    fs.writeFileSync('tests/rendered/'+name+'.html',result.text);
    results.push({test:name+' renders English HTML without runtime warnings or duplicate IDs',status:'pass'});
    await w.happyDOM.close();
  }
  fs.writeFileSync('qa-php-runtime-results.json',JSON.stringify(results,null,2));
  console.log('Rendered '+results.length+' current UI and authentication states.');
  php.exit();
})().catch(error=>{console.error(error);process.exit(1);});
