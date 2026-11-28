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
echo "Forecast tests passed\n";
