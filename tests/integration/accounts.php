<?php

declare(strict_types=1);
// Run only on an explicitly named empty disposable MySQL/Percona database.
foreach (['Accounts','Inventory','Monitoring','Performance','Audit'] as $class) require_once __DIR__.'/../../src/'.$class.'.php';
use Climate\Accounts;
use Climate\Inventory;
use Climate\Monitoring;
use Climate\Performance;
use Climate\Audit;
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$dsn=getenv('CLIMATE_TEST_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:')) throw new RuntimeException('Disposable MySQL DSN required');
$db=new PDO($dsn,getenv('CLIMATE_TEST_USER')?:'',getenv('CLIMATE_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
check(preg_match('/^climate_gateway_test_[a-zA-Z0-9_]+$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn())===1,'Disposable database name required');
check($db->query('SHOW TABLES')->fetchColumn()===false,'Empty database required');
function migrate(PDO $db,int $n): void { foreach(explode(';',file_get_contents(__DIR__.'/../../migrations/'.sprintf('%03d.sql',$n))) as $sql) if(trim($sql)!=='') $db->exec($sql); }
for($n=1;$n<=8;$n++) migrate($db,$n);
$db->exec("INSERT INTO tenants(id,name) VALUES(1,'Tenant A'),(2,'Tenant B')");
$db->exec("INSERT INTO users(id,tenant_id,email,password_hash,role) VALUES(1,1,'a@example.invalid','fixture','admin'),(2,1,'b@example.invalid','fixture','viewer'),(3,2,'c@example.invalid','fixture','admin')");
$home=['id'=>1,'name'=>'Synthetic','zones'=>[['id'=>2,'name'=>'Room','type'=>'HEATING','devices'=>[['serialNo'=>'TEST1']]]],'devices'=>[['serialNo'=>'TEST1','connectionState'=>['value'=>true],'batteryState'=>'NORMAL']]];
$empty=['id'=>2,'name'=>'Empty','zones'=>[],'devices'=>[]];
$db->prepare('INSERT INTO tado_accounts(tenant_id,token_box,pending_box,cache_json,cache_at,quota_used) VALUES (?,?,?,?,?,?)')->execute([1,'encrypted-fixture','pending-fixture',json_encode([$home]),100,17]);
$db->exec("INSERT INTO control_commands(tenant_id,user_id,zone_id,requested_at,command_json,status) VALUES(1,1,'tado_gen1:1:2',100,'{}','verified')");
$db->exec("INSERT INTO performance_tolerance_audit(tenant_id,user_id,change_json) VALUES(1,1,'{}')");
Monitoring::record($db,'1',Inventory::project(['homes'=>[$home]],100));
migrate($db,9); migrate($db,9);
$rows=Accounts::rows($db,'1'); check(count($rows)===1 && $rows[0]['token_box']==='encrypted-fixture' && $rows[0]['pending_box']==='pending-fixture' && (int)$rows[0]['quota_used']===17,'Legacy credentials and quota preserved');
migrate($db,10);
check(Accounts::enabled(Accounts::rows($db,'1')[0]),'Migration defaults existing providers to enabled');
check(count(Audit::read($db,'1',null,null,null,null)['events'])===2,'Legacy audit imported once');
$id=Accounts::create($db,'1','Second');
$db->prepare('UPDATE provider_accounts SET token_box=?,cache_json=?,cache_at=? WHERE tenant_id=? AND account_id=?')->execute(['fixture',json_encode([$home,$empty]),120,1,$id]);
check(count(Accounts::homes($db,'1'))===2 && Accounts::route($db,'1','tado_gen1:1:2')===$id,'Deduplication and routing');
check(!Accounts::homes($db,'2'),'Tenant isolation');
$before=Accounts::rows($db,'1')[1]; Accounts::setEnabled($db,'1',$id,false);
$after=Accounts::rows($db,'1')[1]; check(!Accounts::enabled($after) && $after['token_box']===$before['token_box'] && $after['cache_json']===$before['cache_json'] && $after['quota_used']===$before['quota_used'],'Pause preserves authorization, cache and quota');
check(Accounts::route($db,'1','tado_gen1:1:2')==='1','Enabled shared provider preferred');
try {Accounts::route($db,'1','tado_gen1:2:2'); throw new RuntimeException('Paused home routed');} catch (Climate\ProviderDisabled $e) {}
try {Accounts::setEnabled($db,'2',$id,false);throw new RuntimeException('Foreign provider accepted');} catch (InvalidArgumentException $e) {}
Accounts::setEnabled($db,'1',$id,true);check(Accounts::route($db,'1','tado_gen1:1:2')===$id,'Resume restores routing');
Accounts::saveHidden($db,'1','1',['2']); check(Accounts::hidden($db,'1')===['2'] && Accounts::hidden($db,'2')===[],'Per-user visibility');
check(count(Accounts::homes($db,'1'))===2,'Visibility does not alter inventory');
Accounts::setVisible($db,'1','1','1',false); check(Accounts::hidden($db,'1')===['1','2'],'Single-home save preserves other preferences');
Accounts::setVisible($db,'1','1','1',true); check(Accounts::hidden($db,'1')===['2'],'Single-home save restores visibility');
try { Accounts::saveHidden($db,'2','3',['2']); throw new RuntimeException('Foreign home accepted'); } catch (InvalidArgumentException $e) {}
Monitoring::recordHome($db,'1','1',Inventory::project(['homes'=>[$home]],120));
Monitoring::recordHome($db,'1','2',Inventory::project(['homes'=>[$empty]],130));
check((int)$db->query('SELECT COUNT(*) FROM monitoring_samples')->fetchColumn()===1,'Legacy history intact');
$observations=iterator_to_array(Performance::read($db,'1',100,140,'1')); check(array_column($observations,'at')===[100,120],'Other homes do not create false observations');
$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
$db->beginTransaction(); Audit::observeDevices($db,'1',[$home],120); $home['devices'][0]['connectionState']['value']=false; Audit::observeDevices($db,'1',[$home],130); Audit::observeDevices($db,'1',[$home],130); $db->commit();
check(count(Audit::read($db,'1','1','device','TEST1',null)['events'])===1,'One device event');
check(count(Audit::read($db,'1','1','zone','tado_gen1:1:2',null,['action'=>'device_observed'])['events'])===1,'Room-linked device event');
check(count(Audit::read($db,'1',null,null,null,null,['hidden_homes'=>['1'],'action'=>'device_observed'])['events'])===0,'Visibility filtering');
echo "Multi-account database integration tests passed\n";
