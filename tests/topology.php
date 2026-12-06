<?php
declare(strict_types=1);
require __DIR__.'/../src/Topology.php';
require __DIR__.'/../src/Measurements.php';
require __DIR__.'/../src/Inventory.php';
use Climate\Topology as T;
function check(bool $ok,string $why): void {if(!$ok)throw new RuntimeException($why);}
function reject(callable $fn): void {try{$fn();}catch(InvalidArgumentException|DomainException $e){return;}throw new RuntimeException('Invalid operation accepted');}
function findType(array $d,string $type,string $name): string {foreach($d['nodes'] as $n)if($n['type']===$type&&$n['name']===$name)return $n['id'];throw new RuntimeException('Missing node');}
$now=time();$home=['id'=>'10','name'=>'Imported ground floor','zones'=>[['id'=>'tado_gen1:10:2','name'=>'Kitchen','temperature'=>19.5,'temperature_at'=>gmdate('c',$now),'connectivity'=>'ONLINE']],'devices'=>[['serial'=>'SU123','zones'=>[['id'=>'tado_gen1:10:2']]]]];
$hap=[['serial'=>'SU123','observed_at'=>$now,'temperature'=>19.8,'humidity'=>42],['serial'=>'SU456','observed_at'=>$now-20,'temperature'=>21]];
$d=T::import(T::empty(),[$home],$hap);check(count($d['nodes'])===4,'deduplicate HAP and Cloud');check(T::import($d,[$home],$hap)===$d,'repeat import stable');
$h=findType($d,'home','Imported ground floor');$z=findType($d,'zone','Kitchen');$dev=findType($d,'device','SU456');
$d=T::change($d,['op'=>'add','type'=>'home','name'=>'Building']);$building=findType($d,'home','Building');
$d=T::change($d,['op'=>'group_home','id'=>$h,'parent'=>$building,'name'=>'Ground floor']);check(findType($d,'floor','Ground floor')===$h,'stable imported floor ID');check(T::import($d,[$home],$hap)===$d,'group survives repeat import');
$d=T::change($d,['op'=>'add','type'=>'room','name'=>'Kitchen room','parent'=>$h]);$r=findType($d,'room','Kitchen room');
$d=T::change($d,['op'=>'add','type'=>'installation','name'=>'Boiler','parent'=>$building]);$i=findType($d,'installation','Boiler');
$d=T::change($d,['op'=>'edit','id'=>$dev,'name'=>'Local sensor','parent'=>$r]);
$d=T::change($d,['op'=>'link','kind'=>'serves','from'=>$z,'to'=>$r]);$d=T::change($d,['op'=>'link','kind'=>'serves','from'=>$i,'to'=>$z]);
$channels=['1'=>'temperature','2'=>'temperature','3'=>'power'];
foreach([['1',$building,'outside_temperature',200],['2',$r,'outside_temperature',100],['3',$i,'electrical_power',200]] as [$c,$to,$role,$priority])$d=T::change($d,['op'=>'link','kind'=>'channel','from'=>$c,'to'=>$to,'role'=>$role,'priority'=>$priority],$channels);
$rows=[['id'=>'1','name'=>'Outdoor','latest_value'=>6,'observed_at'=>$now,'max_age_seconds'=>300,'unit'=>'C'],['id'=>'2','name'=>'Local','latest_value'=>7,'observed_at'=>$now-400,'max_age_seconds'=>300,'unit'=>'C'],['id'=>'3','name'=>'WTW','latest_value'=>80,'observed_at'=>$now,'max_age_seconds'=>300,'unit'=>'W']];
$effective=T::sources($d,$r,$rows,$now);check($effective['outside_temperature'][0]['channel_id']==='1','fresh fallback');check($effective['electrical_power'][0]['channel_id']==='3','installation shared via zone');
$rows[1]['observed_at']=$now;check(T::sources($d,$r,$rows,$now)['outside_temperature'][0]['channel_id']==='2','local wins');
check(count(T::observations($d,$r,[$home],$hap,$now))===2,'linked zone and HAP sensor');
check(count(T::observations($d,$r,[],[],$now))===2,'persistent entries unavailable, not removed');
reject(fn()=>T::change($d,['op'=>'link','kind'=>'channel','from'=>'3','to'=>$r,'role'=>'room_temperature'],$channels));
reject(fn()=>T::change($d,['op'=>'link','kind'=>'channel','from'=>'999','to'=>$r,'role'=>'room_temperature'],$channels));
reject(fn()=>T::change($d,['op'=>'delete','id'=>$building]));reject(fn()=>T::change($d,['op'=>'edit','id'=>$h,'name'=>'Loop','parent'=>$h]));reject(fn()=>T::change($d,['op'=>'link','kind'=>'serves','from'=>$z,'to'=>'other-tenant']));
reject(fn()=>Climate\Inventory::assertNonDestructiveDiscovery([],[$home]));reject(fn()=>Climate\Inventory::assertNonDestructiveDiscovery([['id'=>'10','zones'=>[],'devices'=>[]]],[$home]));reject(fn()=>Climate\Inventory::assertNonDestructiveDiscovery([['id'=>'10','zones'=>[],'devices'=>[]]],[]));
$discovery=T::discovery([$home],$hap,$now);check($discovery[0]['cloud_home']==='Imported ground floor','Cloud home label');
$labels=T::labelDevices($discovery,$d);$label=array_values(array_filter($labels,fn($row)=>$row['serial']==='SU456'))[0];check($label['name']==='Local sensor'&&$label['location']===['Building','Ground floor','Kitchen room'],'Configured local discovery name and location');
echo "Topology and inventory resilience tests passed.\n";
