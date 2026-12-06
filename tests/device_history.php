<?php
declare(strict_types=1);
require_once __DIR__.'/../src/DeviceHistory.php';
use Climate\DeviceHistory as D;
function ok(bool $v,string $why): void {if(!$v)throw new RuntimeException($why);}
$now=2000000000;$h=['observed_at'=>$now-10,'temperature'=>21.3,'humidity'=>51,'target_temperature'=>22,'target_state'=>1,'heating_state'=>1];
$s=D::hap($h,$now);ok($s['temperature']===21.3&&$s['target_temperature']===22.0&&$s['heating_demand']===null&&$s['thermostat_output']===true,'HAP own values and binary output, no fabricated demand');
$cloud=D::cloud(['serial'=>'SU1','type'=>'SU02','online'=>true,'zones'=>[['id'=>'z']]],['cache_at'=>$now-10,'zones'=>[['id'=>'z','connectivity'=>'ONLINE','power'=>'ON','temperature'=>19,'humidity'=>60,'heating_demand'=>54,'target_temperature'=>22]]],$now);ok($cloud['temperature']===null&&$cloud['heating_demand']===null&&$cloud['target_temperature']===22.0&&str_contains($cloud['target_source'],'shared'),'No zone temperature/demand copied into device');
$rows=[];for($i=0;$i<=5;$i++)$rows[]=['at'=>$now-300+$i*60,'sample'=>$s];$r=D::report($rows,$s,$now-300,$now,0.2,0.2);ok($r['thermal']&&$r['metrics']['tir_percentage']==0.0&&$r['availability']['availability_percentage']==100.0&&$r['current']['calculated_estimate']===25,'Shared thermal performance and uptime');
ok(D::hap($h,$now+400)['temperature']===null,'Stale HAP unavailable');
echo "Device history provenance, diagnostic demand, TIR and uptime passed\n";
