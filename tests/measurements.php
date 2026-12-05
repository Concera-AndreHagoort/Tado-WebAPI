<?php

declare(strict_types=1);
require __DIR__.'/../src/Measurements.php';
use Climate\Measurements as M;
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
function invalid(callable $fn):void {try{$fn();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Invalid input accepted');}
$r=M::registration(['provider'=>'Shelly','device_key'=>'shelly-1','component_key'=>'temperature:100','quantity'=>'temperature','name'=>'Floor']);
check($r['provider']==='shelly'&&$r['max_age_seconds']===300,'Registration defaults');
foreach(['provider'=>'tado_gen1','device_key'=>'../bad','quantity'=>'unknown','max_age_seconds'=>0,'name'=>''] as $k=>$v)invalid(fn()=>M::registration(array_replace($r,[$k=>$v])));
$zone='tado_gen1:1:2';
check(M::assignment(['zone_id'=>$zone,'measurement_role'=>'floor_temperature','priority'=>10,'max_age_seconds'=>120],'temperature',[$zone])===[$zone,'floor_temperature',10,120],'Assignment');
check(M::assignment(['zone_id'=>null,'measurement_role'=>null],'temperature',[$zone])[0]===null,'Unassignment');
invalid(fn()=>M::assignment(['zone_id'=>'foreign','measurement_role'=>'floor_temperature'],'temperature',[$zone]));
invalid(fn()=>M::assignment(['zone_id'=>$zone,'measurement_role'=>'room_humidity'],'temperature',[$zone]));
$now=1800000000;
check(M::sample(['value'=>0,'observed_at'=>$now],'temperature',$now)===[0.0,$now],'Zero is valid');
foreach([['value'=>101,'observed_at'=>$now],['value'=>null,'observed_at'=>$now],['value'=>20,'observed_at'=>$now+1],['value'=>'20','observed_at'=>$now],['value'=>20,'observed_at'=>0]] as $body)invalid(fn()=>M::sample($body,'humidity',$now));
$base=['provider'=>'shelly','device_key'=>'s1','component_key'=>'temperature:100','name'=>'Probe','zone_id'=>$zone,'measurement_role'=>'room_temperature','unit'=>'°C','max_age_seconds'=>300,'latest_value'=>20.0];
$a=$base+['id'=>'1','priority'=>10,'observed_at'=>$now-301];$b=array_replace($base,['component_key'=>'temperature:101','latest_value'=>0.0])+['id'=>'2','priority'=>20,'observed_at'=>$now-20];
$z=['id'=>$zone,'temperature'=>19.5,'temperature_at'=>gmdate('c',$now-10),'humidity'=>45,'humidity_at'=>gmdate('c',$now-10),'connectivity'=>'ONLINE'];
$result=M::zone($z,[$a,$b],$now);check($result['room_temperature']['value']===0.0&&$result['room_temperature']['selected_source']==='channel:2','Fresh fallback and zero');
check($result['room_temperature']['sources'][0]['status']==='stale','Stale primary status');
$a['observed_at']=$now-30;check(M::zone($z,[$a,$b],$now)['room_temperature']['selected_source']==='channel:1','Primary recovered');
$a['observed_at']=$now-500;$b['observed_at']=$now-500;check(M::zone($z,[$a,$b],$now)['room_temperature']['value']===19.5,'Native fallback');
$z['temperature_retained']=true;check(M::zone($z,[$a,$b],$now)['room_temperature']['value']===null,'Retained native is unavailable');
$z['temperature_retained']=false;$z['provider_enabled']=false;check(M::zone($z,[], $now)['room_temperature']['value']===null,'Disabled native is unavailable');
$z['provider_enabled']=true;$b['zone_id']='tado_gen1:9:9';check(M::zone($z,[$b],$now)['room_temperature']['selected_source']==='native:'.$zone.':temperature','Other room isolation');
$a['priority']=200;$a['observed_at']=$now-10;check(M::zone($z,[$a],$now)['room_temperature']['selected_source']==='native:'.$zone.':temperature','Native preferred over fallback');
$a['priority']=100;check(M::zone($z,[$a],$now)['room_temperature']['selected_source']==='native:'.$zone.':temperature','Native wins equal priority');
$a['priority']=10;$a['measurement_role']='floor_temperature';$a['observed_at']=$now-10;check(M::zone($z,[$a],$now)['floor_temperature']['value']===20.0,'Separate floor role');
$a['observed_at']=$now+5;check(M::zone($z,[$a],$now)['floor_temperature']['value']===null,'Future source rejected');
echo "Measurement registration, validation, source priority and fallback tests passed\n";
