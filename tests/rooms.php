<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Rooms.php';
use Climate\Rooms as R;
function ok(bool $v,string $why): void {if(!$v)throw new RuntimeException($why);}
function reject(callable $fn,string $why): void {try{$fn();}catch(InvalidArgumentException $e){return;}throw new RuntimeException($why);}
$now=2000000000;$at=gmdate('c',$now-10);$rid=str_repeat('a',32);$other=str_repeat('b',32);
$n=fn($id,$type,$name,$parent=null,$source=null)=>compact('id','type','name','parent','source');
$l=fn($id,$from,$to)=>['id'=>$id,'kind'=>'serves','from'=>$from,'to'=>$to,'role'=>'','priority'=>200,'max_age_seconds'=>null];
$doc=['layout_version'=>1,'nodes'=>[$n('h','home','House'),$n('f','floor','Ground','h'),$n($rid,'room','Living','f'),$n($other,'room','Other','f'),$n('d1','device','Thermostat A',null,'tado-serial:SU1'),$n('d2','device','Thermostat B',null,'tado-serial:SU2'),$n('d3','device','Thermostat C',null,'tado-serial:SU3'),$n('s','device','Shelly',null,'tado-serial:shelly1')],'links'=>[$l('1','d1',$rid),$l('2','d2',$rid),$l('3','d3',$rid),$l('4','s',$rid),$l('5','s',$other)]];
$z=fn($id,$temp,$demand)=>['id'=>$id,'name'=>$id,'type'=>'HEATING','temperature'=>$temp,'humidity'=>48,'temperature_at'=>$at,'humidity_at'=>$at,'heating_demand_at'=>$at,'heating_demand'=>$demand,'target_temperature'=>21,'power'=>'ON','overlay_type'=>null,'connectivity'=>'ONLINE'];
$a=$z('tado_gen1:1:1',19.0,0);$b=$z('tado_gen1:1:2',20.0,85);
$d=fn($serial,$zone)=>['serial'=>$serial,'type'=>'SU02','zones'=>[['id'=>$zone['id'],'name'=>$zone['name']]]];
$inv=['homes'=>[['id'=>'1','name'=>'Cloud Home','cache_at'=>$now-5,'provider_enabled'=>true,'zones'=>[$a,$b],'devices'=>[$d('SU1',$a),$d('SU2',$a),$d('SU3',$b)]]]];
$c=fn($id,$quantity,$value,$role,$stamp)=>['id'=>$id,'name'=>$id,'quantity'=>$quantity,'latest_value'=>$value,'observed_at'=>$stamp,'max_age_seconds'=>300,'configured_role'=>$role,'component_key'=>$id];
$local=[['serial'=>'shelly1','name'=>'Shelly','fresh'=>true,'metrics'=>[$c('temp','temperature',20.2,'room_temperature',$now-1),$c('humidity','humidity',52,'room_humidity',$now-1),$c('co2','co2',730,'air_co2',$now-1),$c('target_temperature','temperature',24,'',$now-1),$c('out','temperature',3,'outside_temperature',$now-1)]]];
$r=R::candidates($doc,$inv,[],$local,[],$now)[$rid];
ok(count($r['thermostats'])===3,'Assigned thermostats');ok(isset($r['sources']['temperature']['channel:temp'])&&!isset($r['sources']['temperature']['channel:target_temperature'],$r['sources']['temperature']['channel:out']),'Typed room sensor, not target or weather');
$s=R::settings(['enabled'=>true,'target_temperature'=>21,'sources'=>['temperature'=>['zone:'.$a['id'],'channel:temp'],'humidity'=>['channel:humidity'],'air_quality'=>['channel:co2']],'priority'=>['d1','d3','d2'],'setpoint_devices'=>['d1','d2'],'prediction'=>['use_prediction'=>false]]);
R::validateSelection($r,$s);ok(R::targets($r,$s)===[$a['id']],'One write per zone');
$p=R::project($r,$s,['status'=>'verified'],$now);ok($p['temperature']===19.6&&$p['humidity']===52.0&&$p['air_quality']===730.0,'Room aggregates measurements');ok($p['heating_demand']===0.0&&$p['heating_demand_source']==='d1','Zero wins priority');ok($p['power_demand']===60&&$p['demand_valid'],'Existing independent demand calculation');ok($p['valid_until_unix']===$now+290,'Oldest observation expiry');
foreach(['highest','latest'] as $method){$alt=$s;$alt['aggregation']['temperature']=$method;ok(R::project($r,$alt,[],$now)['temperature']===20.2,$method);}
$alt=$s;$alt['priority']=['d3','d1'];ok(R::project($r,$alt,[],$now)['heating_demand']===85.0,'Ordered priority');
$stale=$r;$stale['zones'][$a['id']]['heating_demand_at']=gmdate('c',$now-301);ok(R::project($stale,$s,[],$now)['heating_demand']===85.0,'Priority fallback');
$stale=$r;foreach($stale['sources']['temperature'] as &$v)$v['observed_at']=$now-301;unset($v);$p=R::project($stale,$s,[],$now);ok(!$p['demand_valid']&&$p['power_demand']===null&&$p['valid_until_unix']===null,'Stale data fails closed');
$future=$r;foreach($future['sources']['temperature'] as &$v)$v['observed_at']=$now+1;unset($v);ok(!R::project($future,$s,[],$now)['demand_valid'],'Future samples rejected');
ok(!R::project($r,R::settings([]),[],$now)['demand_valid'],'Default disabled');ok(!R::project($r,$s,['status'=>'unconfirmed'],$now)['demand_valid'],'Unconfirmed actuator withholding');
$alt=$s;$alt['mode']='off';ok(R::project($r,$alt,[],$now)['power_demand']===0,'Off valid zero');$alt['mode']='timer';$alt['timer_until']=$now-1;$alt['setpoint_devices']=[];ok(R::project($r,$alt,[],$now)['mode']==='OFF','Local timer expires off');
$alt=$s;$alt['sources']['temperature']=['channel:temp'];$alt['priority']=[];$alt['setpoint_devices']=[];ok(R::project($r,$alt,[],$now)['power_demand']===30,'Sensor-only room controls independent of Tado');
$alt['target_temperature']=20;ok(R::project($r,$alt,[],$now)['power_demand']===0,'Warm room stops demand');
$alt['sources']['temperature']=['unknown'];reject(fn()=>R::validateSelection($r,$alt),'Unknown source accepted');reject(fn()=>R::settings(['target_temperature'=>30]),'Unsafe target accepted');reject(fn()=>R::settings(['comfort_minimum'=>23,'maximum_setpoint'=>20]),'Reversed bounds accepted');
$shared=$doc;$shared['links'][]=$l('6','d1',$other);$conflict=R::candidates($shared,$inv,[],$local,[],$now)[$rid];reject(fn()=>R::targets($conflict,$s),'Shared zone control accepted');
putenv('CLIMATE_ENVIRONMENT=beta');ok(!R::physicalAllowed(['physical_control'=>['enabled'=>true]]),'Beta never physically controls');putenv('CLIMATE_ENVIRONMENT=production');ok(!R::physicalAllowed([])&&R::physicalAllowed(['physical_control'=>['enabled'=>true]]),'Explicit production opt-in');putenv('CLIMATE_ENVIRONMENT');
$p=R::project($r,$s,['status'=>'verified'],$now);$rows=[];for($i=0;$i<5;$i++)$rows[]=$p+['sample_at'=>$now-300+$i*60];$report=R::report($rows,$p,$s,$now-300,$now);ok(count($report['points'])===5&&isset($report['regulation'],$report['metrics'],$report['temperature_forecast']),'Compatible room graph and performance report');
echo "Physical room source selection, safety, demand, synchronization targets and reporting passed\n";
