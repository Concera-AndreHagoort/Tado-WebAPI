<?php
require_once __DIR__.'/../src/PredictionHistory.php';
use Climate\PredictionSettings as S;
use Climate\Forecast;
use Climate\PredictionHistory;
function verify($ok,$message){if(!$ok) throw new RuntimeException($message);}
$now=2000000000;$s=S::validate([]);
$z=['type'=>'HEATING','power'=>'ON','temperature'=>19.5,'target_temperature'=>20,'temperature_at'=>gmdate('c',$now),'connectivity'=>'ONLINE','heating_demand'=>69];
$f=['status'=>'estimated','hours'=>[['temperature_c'=>18.8]]];
$d=S::demand($z,$f,$s,.2,$now,$now);
verify($d['power_demand']===33 && $d['prediction_used'],'Independent anticipatory demand');
verify(S::demand($z,[],$s,.2,$now,$now)['power_demand']===15,'Fallback current demand');
verify(S::demand($z,$f,$s,.2,$now,$now+2701)['power_demand']===null,'Stale demand');
verify(S::demand(array_replace($z,['power'=>'OFF']),$f,$s,.2,$now,$now)['power_demand']===0,'Off demand');
verify(S::demand(array_replace($z,['temperature_retained'=>true]),$f,$s,.2,$now,$now)['power_demand']===null,'Retained demand');
verify(S::demand($z,$f,S::validate(['demand_enabled'=>false]),.2,$now,$now)['power_demand']===null,'Disabled demand');
try {S::validate(['demand_band'=>0]);throw new RuntimeException('Invalid band accepted');}catch(InvalidArgumentException $e){}
$rows=[];foreach([20,10,0] as $m){$at=$now-$m*60;$rows[$at]=array_replace($z,['temperature_at'=>gmdate('c',$at),'temperature'=>19.5+$m/100]);}
verify(Forecast::estimate($rows,$z,$now,$now)['status']==='unavailable','Default history');
$f=Forecast::estimate($rows,$z,$now,$now,S::validate(['minimum_minutes'=>15]));verify($f['status']==='estimated','Configured history');
$r=PredictionHistory::enrich($z,$f,$s,.2,$now,$now);verify(count($r['temperature_forecast']['hours'])===4 && $r['temperature_forecast']['hours'][3]['at']===$now+14400,'Forecast timestamp');
verify($z['heating_demand']===69,'Tado demand unchanged');
echo "Prediction settings and calculated demand tests passed\n";
