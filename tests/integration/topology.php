<?php
declare(strict_types=1);
// This test creates schema and a failure trigger only in an explicitly named empty disposable database.
require __DIR__.'/../../src/Topology.php';
require __DIR__.'/../../src/Audit.php';
require __DIR__.'/../../src/UserAccounts.php';
use Climate\Topology;
use Climate\Audit;
function check(bool $ok,string $why): void {if(!$ok)throw new RuntimeException($why);}
$dsn=getenv('CLIMATE_TEST_DSN');
if(!$dsn||!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Set CLIMATE_TEST_DSN to an empty disposable MySQL database');
$db=new PDO($dsn,getenv('CLIMATE_TEST_USER')?:'',getenv('CLIMATE_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$name=$db->query('SELECT DATABASE()')->fetchColumn();
check(is_string($name)&&preg_match('/^climate_gateway_test_[a-zA-Z0-9_]+$/D',$name)===1,'Disposable database name required');
check($db->query('SHOW TABLES')->fetchColumn()===false,'Test database must be empty');
for($i=1;$i<=15;$i++)foreach(explode(';',file_get_contents(__DIR__.'/../../migrations/'.sprintf('%03d.sql',$i))) as $sql)if(trim($sql)!=='')$db->exec($sql);
$db->exec("INSERT INTO tenants(id,name) VALUES(1,'Test one'),(2,'Test two')");
$db->exec("INSERT INTO users(id,tenant_id,email,password_hash,role) VALUES(10,1,'test@example.invalid','not-a-password','admin')");
$context=Audit::context(['user_id'=>'10','key_id'=>null],true,['REMOTE_ADDR'=>'192.0.2.1']);
$doc=Topology::mutate($db,'1',['revision'=>0,'op'=>'add','type'=>'home','name'=>'Before'],$context);
$id=$doc['nodes'][0]['id'];
$doc=Topology::mutate($db,'1',['revision'=>1,'op'=>'edit','id'=>$id,'name'=>'After','parent'=>null],$context);
$events=Audit::read($db,'1',null,null,null,null,['action'=>'topology_change'])['events'];
check(count($events)===2&&$events[0]['actor_id']==='10','Topology audit actor and filter');
check($events[0]['before']['nodes'][0]['name']==='Before'&&$events[0]['after']['nodes'][0]['name']==='After','Audit includes readable before/after delta');
check($events[0]['before']['revision']===1&&$events[0]['after']['revision']===2,'Audit records revision transition');
$db->exec("CREATE TRIGGER reject_topology_audit BEFORE INSERT ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic audit failure'");
try{
    try{Topology::mutate($db,'1',['revision'=>2,'op'=>'edit','id'=>$id,'name'=>'Must roll back','parent'=>null],$context);throw new RuntimeException('Expected injected audit failure');}
    catch(PDOException $e){check($e->getCode()==='45000','Expected only the injected failure');}
    check(Topology::read($db,'1')===$doc,'Audit failure must roll back topology revision and data');
    check((int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn()===2,'Audit failure must not partially commit');
}finally{$db->exec('DROP TRIGGER reject_topology_audit');}
try{Topology::mutate($db,'1',['revision'=>1,'op'=>'delete','id'=>$id],$context);throw new RuntimeException('Stale revision accepted');}
catch(Climate\AccountException $e){check($e->status===409,'Revision conflict status');}
check(Topology::read($db,'1')===$doc&&Topology::read($db,'2')['revision']===0,'Revision conflict and tenant isolation');
$doc=Topology::mutate($db,'1',['revision'=>2,'op'=>'add','type'=>'installation','name'=>'Boiler','parent'=>$id],$context);
$installation=$doc['nodes'][1]['id'];
Topology::mutate($db,'1',['revision'=>3,'op'=>'link','kind'=>'serves','from'=>$installation,'to'=>$id],$context);
$event=Audit::read($db,'1',null,null,null,null,['action'=>'topology_change'])['events'][0];
check($event['after']['links'][0]['from_name']==='Boiler'&&$event['after']['links'][0]['to_name']==='After','Assignment audit retains readable entity names');
echo "Topology and audit transaction integration tests passed.\n";
