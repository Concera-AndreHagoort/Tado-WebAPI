<?php

declare(strict_types=1);
require __DIR__.'/../src/Forecast.php';
use Climate\Forecast;
$now=2000000000;
$base=['power'=>'ON','target_temperature'=>22,'connectivity'=>'ONLINE','temperature_at'=>gmdate('c',$now-86400)];
$rows=[];
foreach ([120=>18.0,90=>18.5,60=>19.0,30=>19.5,0=>20.0] as $minutes=>$value) $rows[$now-$minutes*60]=$base+['temperature'=>$value];
function check(bool $ok,string $message):void {if(!$ok) throw new RuntimeException($message);}
$r=Forecast::estimate($rows,$rows[$now],$now,$now);
check($r['status']==='estimated' && array_column($r['hours'],'temperature_c')===[21.0,22.0,23.0,24.0],'Increasing trend');
check($r['hours'][3]['at']===$now+14400,'Four hour timestamp');
foreach($rows as &$z)$z['temperature']=20.0;unset($z);
$r=Forecast::estimate($rows,$rows[$now],$now,$now);
check(array_column($r['hours'],'temperature_c')===[20.0,20.0,20.0,20.0],'Constant sensor values valid');
$off=$rows[$now];$off['power']='OFF';
check(Forecast::estimate($rows,$off,$now,$now)['reason']==='insufficient_consistent_history','Power transition resets history');
$changed=$rows[$now];$changed['target_temperature']=23;
check(Forecast::estimate($rows,$changed,$now,$now)['status']==='unavailable','Setpoint transition resets history');
$offline=$rows[$now];$offline['connectivity']='OFFLINE';
check(Forecast::estimate($rows,$offline,$now,$now)['status']==='unavailable','Offline');
$retained=$rows[$now]+['temperature_retained'=>true];
check(Forecast::estimate($rows,$retained,$now,$now)['status']==='unavailable','Retained');
check(Forecast::estimate($rows,$rows[$now],$now,$now+2701)['status']==='unavailable','Stale');
check(Forecast::estimate([$now=>$rows[$now]],$rows[$now],$now,$now)['status']==='unavailable','Insufficient history');
$gap=[$now=>$rows[$now],$now-3600=>$rows[$now-3600],$now-7200=>$rows[$now-7200]];
check(Forecast::estimate($gap,$rows[$now],$now,$now)['status']==='unavailable','Gap');
// Demand is additive and does not replace the provider's measured heating demand.
$warming=[];
foreach ([120=>18.7,90=>18.9,60=>19.1,30=>19.3,0=>19.5] as $minutes=>$value) {
    $warming[$now-$minutes*60]=array_replace($base,['temperature'=>$value,'target_temperature'=>21,'heating_demand'=>83]);
}
$r=Forecast::estimate($warming,$warming[$now],$now,$now);
check(array_column($r['hours'],'temperature_c')===[19.9,20.3,20.7,21.1],'Temperature forecast unchanged');
check(array_column($r['hours'],'heating_demand')===[55,35,15,0],'Hourly demand');
check($r['heating_demand_method']==='proportional_temperature_deficit' && $r['heating_demand_band_c']===2.0,'Demand model metadata');
check($warming[$now]['heating_demand']===83,'Measured demand preserved');
foreach ([22=>100,21=>50,20=>0,19=>0] as $target=>$expected) {
    $constant=array_map(static fn($z)=>array_replace($z,['target_temperature'=>$target]),$rows);
    $r=Forecast::estimate($constant,$constant[$now],$now,$now);
    check(array_column($r['hours'],'heating_demand')===array_fill(0,4,$expected),'Demand bounds and target');
}
$offRows=array_map(static fn($z)=>array_replace($z,['power'=>'OFF','target_temperature'=>null]),$rows);
check(array_column(Forecast::estimate($offRows,$offRows[$now],$now,$now)['hours'],'heating_demand')===[0,0,0,0],'OFF demand');
check(array_column(Forecast::estimate($rows,$off,$now,$now)['hours'],'heating_demand')===[0,0,0,0],'Fresh OFF despite insufficient history');
$missing=$rows[$now]; $missing['target_temperature']=null;
foreach ([$offline,$retained,$missing] as $invalid) {
    check(array_column(Forecast::estimate($rows,$invalid,$now,$now)['hours'],'heating_demand')===[null,null,null,null],'Invalid observation demand');
}
check(array_column(Forecast::estimate($rows,$rows[$now],$now,$now+2701)['hours'],'heating_demand')===[null,null,null,null],'Stale demand');
check(array_column(Forecast::estimate([$now=>$rows[$now]],$rows[$now],$now,$now)['hours'],'heating_demand')===[null,null,null,null],'Insufficient history demand');
$steep=[];
foreach ([120=>40,90=>45,60=>50,30=>55,0=>60] as $minutes=>$value) $steep[$now-$minutes*60]=$base+['temperature'=>$value];
check(array_column(Forecast::estimate($steep,$steep[$now],$now,$now)['hours'],'heating_demand')===[null,null,null,null],'Out-of-range prediction demand');
echo "Forecast tests passed\n";

