<?php
declare(strict_types=1);
require __DIR__.'/../src/Topology.php';
use Climate\HapInventory;
use Climate\Topology;
function check(bool $ok,string $why): void {if(!$ok)throw new RuntimeException($why);}
$now=10000;
$first=['serial'=>'TEST1','account_id'=>'4','bridge_id'=>'aa:bb:cc:dd:ee:ff','bridge_name'=>'First','observed_at'=>$now-10,'missing'=>false,'temperature'=>19.5,'humidity'=>42];
$second=array_replace($first,['account_id'=>'5','bridge_id'=>'11:22:33:44:55:66','bridge_name'=>'Second','observed_at'=>$now-1000,'missing'=>true,'temperature'=>10]);
$devices=HapInventory::devices([$first,$second],$now);
check(count($devices)===1&&count($devices[0]['hap_sources'])===2,'Physical serial deduplication retains both bridge sources');
check($devices[0]['fresh']&&$devices[0]['temperature']===19.5&&$devices[0]['bridge_name']==='First','Missing source must not hide recent readings');
check($devices===HapInventory::devices([$second,$first],$now),'Missing source ordering must not change selected readings');
$second['missing']=false;$second['observed_at']=$now-5;
$fresh=HapInventory::devices([$first,$second],$now)[0];
check($fresh['temperature']===10.0&&$fresh['bridge_name']==='Second','Latest fresh nonmissing source is selected for display');
$future=array_replace($second,['observed_at'=>$now+1]);
check(HapInventory::devices([$future,$first],$now)[0]['bridge_name']==='First','Future timestamps cannot outrank valid readings');
$missing=array_replace($first,['missing'=>true]);$d=HapInventory::devices([$missing],$now)[0];
check(!$d['fresh']&&$d['temperature']===null,'Missing observations do not expose live readings');
$stale=array_replace($first,['observed_at'=>$now-301]);$d=HapInventory::devices([$stale],$now)[0];
check(!$d['fresh']&&$d['observed_at']===$now-301,'Stale timestamps remain stale');
$d=Topology::discovery([],[$first,$second],$now)[0];
check(!$d['cloud']&&$d['hap']&&$d['control_enabled']===false&&!isset($d['home_id']),'Local discovery must not fabricate Cloud membership or controls');
$d=Topology::discovery([['id'=>'1','name'=>'Home','devices'=>[['serial'=>'TEST1','type'=>'SU02','zones'=>[['name'=>'Room']]]]]],[$first],$now)[0];
check($d['cloud']&&$d['hap']&&$d['cloud_home']==='Home'&&$d['cloud_zones']===['Room'],'Cloud and HAP metadata retained together');
check(in_array('Tado-Cloud-API / Home / Room / Smart Thermostat TEST1',$d['provider_paths'],true),'Full cloud provider path');
check(in_array('Tado-HAP / First / Smart Thermostat TEST1',$d['provider_paths'],true),'HAP provider path does not invent a room');
$multiple=Topology::discovery([['id'=>'1','name'=>'Home','devices'=>[['serial'=>'TEST1','type'=>'SU02','zones'=>[['name'=>'Room'],['name'=>'Kitchen']]]]]],[], $now)[0];
check(count($multiple['provider_paths'])===2,'Preserve every reported provider room membership');
// Shape of the supplied diagnostic: 20 records, 11 unique devices, three missing on one source only.
$all=[];
foreach(range(1,10) as $serial)$all[]=array_replace($first,['serial'=>'TEST'.$serial,'missing'=>in_array($serial,[1,2],true),'observed_at'=>$now-61]);
foreach(array_merge(range(1,9),[11]) as $serial)$all[]=array_replace($second,['serial'=>'TEST'.$serial,'missing'=>$serial===3,'observed_at'=>$now-58]);
$all=HapInventory::devices($all,$now);
check(count($all)===11&&count(array_filter($all,static fn($d)=>$d['fresh']))===11,'All eleven unique serials retain a recent observation from at least one source');
echo "Local discovery deduplication, freshness and provenance tests passed.\n";
