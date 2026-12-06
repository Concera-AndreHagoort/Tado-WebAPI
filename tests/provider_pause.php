<?php

declare(strict_types=1);
require __DIR__.'/../src/Accounts.php';
require __DIR__.'/../src/Inventory.php';
require __DIR__.'/../src/Forecast.php';
require __DIR__.'/../src/MonitorRunner.php';
use Climate\Accounts;
use Climate\Inventory;
use Climate\Forecast;
use Climate\ProviderHealth;
use Climate\ProviderDisabled;
use Climate\MonitorRunner;
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$now=time();
$home=['id'=>1,'name'=>'Home','zones'=>[['id'=>2,'name'=>'Room','type'=>'HEATING']],'devices'=>[['serialNo'=>'TEST']]];
$row=['tenant_id'=>1,'account_id'=>1,'name'=>'Paused','token_box'=>'opaque','cache_at'=>$now,'cache_json'=>json_encode([$home]),'enabled'=>0,'quota_day'=>gmdate('Y-m-d'),'quota_used'=>100];
$active=array_replace($row,['account_id'=>2,'enabled'=>1,'cache_at'=>$now-60]);
check(Accounts::enabled($active) && !Accounts::enabled($row),'Enabled values');
check(Accounts::enabled(['name'=>'legacy']),'Default enabled');
try { Accounts::requireEnabled($row); throw new RuntimeException('Pause guard missing'); } catch (ProviderDisabled $e) {}
Accounts::requireEnabled($active);
$merged=Accounts::merge([$row,$active]);
check($merged[0]['account_id']==='2' && $merged[0]['provider_enabled'],'Enabled duplicate preferred');
$merged=Accounts::merge([$row]);
check(count($merged)===1 && !$merged[0]['provider_enabled'],'Retain paused inventory');
$inventory=Inventory::project(['homes'=>$merged],$now);
$zone=Inventory::entities($inventory,'zones')[0]; $device=Inventory::entities($inventory,'devices')[0];
check(!$zone['provider_enabled'] && $zone['data_stale'] && !$zone['control_enabled'] && $device['data_stale'],'Paused data marked read-only and stale');
check($inventory['homes'][0]['data_stale'],'Home stale marker');
$summary=Accounts::summaries([$row])[0];
check($summary['connected'] && !$summary['enabled'] && !isset($summary['token_box']),'Credentials remain stored and private');
$health=ProviderHealth::describe($row,100,$now);
check($health['status']==='disabled' && $health['next_refresh_at']===null,'Pause takes priority over quota');
$forecast=Forecast::estimate([], $zone, $now, $now);
check($forecast['status']==='unavailable' && $forecast['reason']==='provider_disabled' && count($forecast['hours'])===4,'Paused forecast unavailable');
foreach($forecast['hours'] as $point) check($point['heating_demand']===null && $point['temperature_c']===null,'No paused predictions');
check(MonitorRunner::run([['tenant_id'=>1,'account_id'=>1]],static fn()=>throw new ProviderDisabled('Provider account disabled'),static fn()=>null,100,$now)===0,'Pause race is not a provider failure');
// Verify that the database write touches only the enabled field, is tenant-scoped and uses the existing tenant lock.
class FakeStatement extends PDOStatement {
    public function __construct(private FakeDatabase $db, private string $sql) {}
    public function execute(?array $params=null): bool { $this->db->calls[]=[$this->sql,$params]; return true; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed { return $this->db->row; }
    public function fetchColumn(int $column=0): mixed { return str_contains($this->sql,'GET_LOCK') ? $this->db->lock : $this->db->exists; }
}
class FakeDatabase extends PDO {
    public array $calls=[]; public bool $lock=true; public bool $exists=true; public array $row=[];
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false { return new FakeStatement($this,$query); }
}
$db=new FakeDatabase(); Accounts::setEnabled($db,'1','2',false);
check($db->calls===[['SELECT GET_LOCK(?,5)',[Climate\Environment::lockName('1')]],['SELECT account_id FROM provider_accounts WHERE tenant_id=? AND account_id=?',['1','2']],['UPDATE provider_accounts SET enabled=? WHERE tenant_id=? AND account_id=?',[0,'1','2']],['SELECT RELEASE_LOCK(?)',[Climate\Environment::lockName('1')]]],'Tenant scoped pause under existing provider lock');
$db->calls=[]; Accounts::setEnabled($db,'1','2',true); check($db->calls[2][1]===[1,'1','2'],'Enable preserves stored state');
$db->calls=[]; $db->exists=false; try {Accounts::setEnabled($db,'1','9',false);throw new RuntimeException('Unknown provider accepted');} catch(InvalidArgumentException $e) {} check(count($db->calls)===3 && str_contains($db->calls[2][0],'RELEASE_LOCK'),'Unknown account releases lock without writing');
$db->calls=[];$db->lock=false;try {Accounts::setEnabled($db,'1','2',false);throw new RuntimeException('Busy lock accepted');} catch(DomainException $e) {} check(count($db->calls)===1,'No write while provider busy');
// Exercise the real provider dispatch without making any cloud calls.
require __DIR__.'/../src/ProviderConfig.php';
require __DIR__.'/../src/Tado.php';
$dir=sys_get_temp_dir().'/cg-pause-'.bin2hex(random_bytes(8)); mkdir($dir,0700);
file_put_contents($dir.'/key',str_repeat('a',64));
file_put_contents($dir.'/config.php','<?php return '.var_export(['providers'=>['tado_gen1'=>['encryption_key_file'=>$dir.'/key']]],true).';');
$oldConfig=getenv('CLIMATE_CONFIG'); putenv('CLIMATE_CONFIG='.$dir.'/config.php');
try {
    $db->lock=true; $db->exists=true; $db->row=$row;
    $tado=new Climate\Tado($db,'1','1');
    foreach(['start','poll','refresh'] as $action) {
        $db->calls=[];
        try {$tado->run($action,true);throw new RuntimeException('Paused cloud action accepted');} catch(ProviderDisabled $e) {}
        check(count($db->calls)===3 && str_contains($db->calls[2][0],'RELEASE_LOCK'),'Cloud action rejected before network or credential use');
    }
    $db->calls=[];
    try {$tado->control('tado_gen1:1:2','1',['mode'=>'off'],[]);throw new RuntimeException('Paused control accepted');} catch(ProviderDisabled $e) {}
    check(count($db->calls)===3 && str_contains($db->calls[2][0],'RELEASE_LOCK'),'Physical control rejected before network or audit write');
    $status=$tado->run('status');check($status['connected'] && !$status['enabled'] && $status['health']['status']==='disabled','Local status still works');
    check($tado->run('discover')['cached'],'Local cache remains readable');
} finally {unlink($dir.'/key');unlink($dir.'/config.php');rmdir($dir);putenv($oldConfig===false?'CLIMATE_CONFIG':'CLIMATE_CONFIG='.$oldConfig);}
echo "Provider pause tests passed\n";
