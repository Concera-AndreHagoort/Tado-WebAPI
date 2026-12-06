<?php

declare(strict_types=1);
// Run only on an explicitly designated, empty disposable MySQL/Percona database.
require __DIR__ . '/../../src/Audit.php';
require __DIR__ . '/../../src/Inventory.php';
require __DIR__ . '/../../src/Tolerances.php';
use Climate\Audit;
use Climate\Tolerances;
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$dsn = getenv('CLIMATE_TEST_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:')) throw new RuntimeException('Set CLIMATE_TEST_DSN to a disposable MySQL database');
$db = new PDO($dsn,getenv('CLIMATE_TEST_USER') ?: '',getenv('CLIMATE_TEST_PASSWORD') ?: '',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$name = $db->query('SELECT DATABASE()')->fetchColumn();
check(is_string($name) && preg_match('/^climate_gateway_test_[a-zA-Z0-9_]+$/D',$name) === 1,'Disposable database name required');
check($db->query('SHOW TABLES')->fetchColumn()===false,'Test database must be empty');
function migrate(PDO $db, string $file): void
{
    foreach (explode(';',file_get_contents($file)) as $sql) if (trim($sql)!=='') $db->exec($sql);
}
$root = __DIR__ . '/../../migrations/';
for ($n=1;$n<=7;$n++) migrate($db,$root.sprintf('%03d.sql',$n));
$db->exec("INSERT INTO tenants(id,name) VALUES (1,'Synthetic one'),(2,'Synthetic two')");
$db->exec("INSERT INTO users(id,tenant_id,email,password_hash,role) VALUES (10,1,'fixture@example.invalid','not-a-real-password-hash','admin')");
$db->exec("INSERT INTO monitoring_samples (tenant_id,observed_at,inventory_json) VALUES (1,1,'{}')");
$db->exec("INSERT INTO control_commands (tenant_id,user_id,zone_id,requested_at,command_json,status) VALUES (1,10,'tado_gen1:1:2',1,'{}','verified')");
$db->exec("INSERT INTO performance_tolerance_audit (tenant_id,user_id,change_json) VALUES (1,10,'{}')");
$tables=['monitoring_samples','control_commands','performance_tolerance_audit'];
$before=[]; foreach ($tables as $table) $before[$table]=$db->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
migrate($db,$root.'008.sql'); migrate($db,$root.'008.sql');
foreach ($tables as $table) check($before[$table]===$db->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC),'Migration changed '.$table);
$state=['link'=>['state'=>'ONLINE'],'setting'=>['power'=>'ON','temperature'=>['celsius'=>20]],'overlay'=>null];
$home=['id'=>1,'name'=>'Synthetic','zones'=>[['id'=>2,'name'=>'Room','type'=>'HEATING','devices'=>[['serialNo'=>'TEST1']]]],'devices'=>[['serialNo'=>'TEST1','deviceType'=>'VA02'],['serialNo'=>'BRIDGE1','deviceType'=>'IB01']],'zone_states'=>[2=>$state]];
migrate($db,$root.'009.sql');
check(count(events($db))===2,'Legacy audit imported');
$db->exec('DELETE FROM audit_events'); // reset fixture events before testing new observations
$db->prepare('INSERT INTO provider_accounts(tenant_id,account_id,token_box,cache_json) VALUES (?,?,?,?)')->execute([1,1,'synthetic-not-a-token',json_encode([$home])]);
function observe(PDO $db, array $home, int $at): void
{
    $db->beginTransaction();
    try { Audit::observe($db,'1',[$home],$at); $db->commit(); }
    catch (Throwable $error) { $db->rollBack(); throw $error; }
}
function events(PDO $db, string $tenant='1', ?string $home=null, ?string $scope=null, ?string $entity=null, ?string $cursor=null, array $filters=[]): array
{
    return Audit::read($db,$tenant,$home,$scope,$entity,$cursor,$filters)['events'];
}
observe($db,$home,100); observe($db,$home,110);
check(count(events($db))===0,'First/unchanged observation');
$home['zone_states'][2]['setting']['temperature']['celsius']=21;
observe($db,$home,120); observe($db,$home,120); observe($db,$home,130);
$rows=events($db); check(count($rows)===1 && $rows[0]['origin']==='external_provider' && $rows[0]['actor_id']===null && $rows[0]['ip_address']===null,'External change once');
check(count(events($db,'1','1','zone','tado_gen1:1:2'))===1,'Room scope');
check(count(events($db,'1','1','device','TEST1'))===1,'Device association');
check(count(events($db,'1','2','device','TEST1'))===0 && count(events($db,'2'))===0,'Tenant/home isolation');
Audit::validateScope($db,'1','device','1','BRIDGE1');
try { Audit::validateScope($db,'2','device','1','TEST1'); throw new RuntimeException('Cross-tenant scope accepted'); } catch (InvalidArgumentException $error) {}
$context=Audit::context(['user_id'=>'10','key_id'=>'20'],true,['REMOTE_ADDR'=>'192.0.2.1']);
$old=Audit::settings($home['zone_states'][2]);
$home['zone_states'][2]['setting']['temperature']['celsius']=22;
$new=Audit::settings($home['zone_states'][2]);
$db->exec("INSERT INTO control_commands(tenant_id,user_id,zone_id,requested_at,command_json,status) VALUES(1,10,'tado_gen1:1:2',135,'{}','verified')");
$id=$db->lastInsertId();
$db->beginTransaction();
Audit::record($db,'1','1','zone','tado_gen1:1:2','command_intent','requested',$context,$old,['mode'=>'manual'],$id,null,135,135);
Audit::record($db,'1','1','zone','tado_gen1:1:2','command_result','verified',$context,$old,$new,$id,null,136,136);
$db->commit();
observe($db,$home,140); observe($db,$home,150);
$rows=events($db); check(count($rows)===4 && $rows[0]['confidence']==='correlated' && $rows[0]['command_id']===$id,'One correlated observation with separate intent/result');
check($rows[0]['actor_name']==='fixture@example.invalid','Actor name resolved within tenant');
$home['zone_states'][2]['link']['state']='OFFLINE'; observe($db,$home,160);
$home['zone_states'][2]['link']['state']='ONLINE'; $home['zone_states'][2]['setting']['temperature']['celsius']=23; observe($db,$home,170);
check(count(events($db))===4,'Offline recovery establishes baseline');
Tolerances::save($db,'1','10','zone','1','tado_gen1:1:2',['lower'=>0.3,'upper'=>0.4],$context);
Tolerances::save($db,'1','10','zone','1','tado_gen1:1:2',['inherit'=>true],$context);
check((int)$db->query('SELECT COUNT(*) FROM performance_tolerance_audit')->fetchColumn()===1,'No duplicate tolerance log');
check(count(events($db,'1','1','device','TEST1'))===6,'Device tolerance events');
check(count(events($db,'1',null,null,null,null,['origin'=>'external_provider']))===1,'Origin filtering');
for ($i=0;$i<101;$i++) Audit::record($db,'2','','simulator','1','simulator_mode','applied',$context,null,['mode'=>'off']);
$page=Audit::read($db,'2',null,null,null,null); check(count($page['events'])===100 && $page['next_cursor']!==null,'Page limit');
check($page['events'][0]['actor_name']===null,'Cross-tenant actor name must not leak');
$page=Audit::read($db,'2',null,null,null,$page['next_cursor']); check(count($page['events'])===1 && $page['next_cursor']===null,'Next page');
check(count(events($db))===6,'Pagination tenant isolation');
echo "Audit database integration tests passed; discard the disposable database after inspection.\n";
