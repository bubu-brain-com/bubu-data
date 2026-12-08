const fs=require('fs'),assert=require('assert'),harness=require('./repository-harness.cjs');
(async()=>{
 const env=await harness('grant-regression',963);
 let results;
 try{
 const r=await env.run(`
 $s=new RepositoryService('owner');$repo=$s->call('repo_create',['name'=>'Revocation regression','scope_path'=>'/Project'])['repository']['id'];
 $a=db()->query("SELECT * FROM agent_tokens WHERE name='Agent A'")->fetch();$id=$a['id'];$tests=[];
 function check($ok,$name){global $tests;$tests[]=['test'=>$name,'status'=>$ok?'pass':'fail'];}
 $s->call('repo_grant',['repo_id'=>$repo,'agent_id'=>$id,'permissions'=>['read'=>true,'write'=>true]]);
 $q=db()->prepare('UPDATE agent_tokens SET folder=? WHERE id=?');$q->execute(['/Outside',$id]);
 try{$s->call('repo_grant',['repo_id'=>$repo,'agent_id'=>$id,'permissions'=>['read'=>true]]);check(false,'Out-of-scope new access stays denied');}catch(DomainException $e){check(true,'Out-of-scope new access stays denied');}
 try{$s->call('repo_grant',['repo_id'=>$repo,'agent_id'=>$id,'permissions'=>[]]);check(true,'Owner can revoke after agent folder reassignment');}catch(DomainException $e){check(false,'Owner can revoke after agent folder reassignment');}
 $stmt=db()->prepare('SELECT COUNT(*) FROM repo_grants WHERE repo_id=? AND agent_id=?');$stmt->execute([$repo,$id]);check((int)$stmt->fetchColumn()===0,'Revocation removes the grant');
 $q->execute(['/Project',$id]);$a=db()->query("SELECT * FROM agent_tokens WHERE name='Agent A'")->fetch();
 try{(new RepositoryService('owner',$a))->call('repo_files',['repo_id'=>$repo]);check(false,'Reassigning the folder back does not resurrect revoked access');}catch(DomainException $e){check(true,'Reassigning the folder back does not resurrect revoked access');}
 $again=$s->call('repo_grant',['repo_id'=>$repo,'agent_id'=>$id,'permissions'=>[]]);check(!empty($again['ok']),'Repeated revocation is idempotent');
 try{$s->call('repo_grant',['repo_id'=>$repo,'agent_id'=>$id,'permissions'=>['write'=>true]]);check(false,'Write grant still requires explicit read');}catch(DomainException $e){check(true,'Write grant still requires explicit read');}
 echo json_encode($tests);
 `);results=JSON.parse(r.text);
 }finally{env.close();}
 fs.writeFileSync('qa-repository-regressions.json',JSON.stringify(results,null,2));console.log(JSON.stringify(results));if(results.some(r=>r.status==='fail'))process.exitCode=1;
})().catch(e=>{console.error(e);process.exit(1)});
