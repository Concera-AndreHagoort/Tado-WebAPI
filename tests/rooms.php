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
$disabled=R::settings(['enabled'=>false]);$plan=R::prepareUpdate($r,$disabled,'setpoint',['revision'=>0,'temperature'=>22],$now);ok(!$plan['settings']['enabled']&&$plan['settings']['target_temperature']===22.0&&$plan['command']&&$plan['targets']===[],'Disabled/unconfigured room accepts a logical setpoint without enabling demand');
$off=$s;$off['mode']='off';$plan=R::prepareUpdate($r,$off,'setpoint',['revision'=>1,'temperature'=>22],$now);ok($plan['settings']['mode']==='manual'&&$plan['targets']===[$a['id']],'Setpoint enters manual and deduplicates selected zone');
$unavailable=$s;$unavailable['sources']['temperature']=['retired'];$unavailable['setpoint_devices']=['gone','d1'];$plan=R::prepareUpdate($r,$unavailable,'setpoint',['revision'=>1,'temperature'=>22],$now);ok($plan['targets']===[$a['id']]&&$plan['unavailable']===['gone']&&$plan['settings']['target_temperature']===22.0,'Unavailable targets do not block logical setpoint or other verified targets');
reject(fn()=>R::prepareUpdate($r,$disabled,'setpoint',['revision'=>0,'temperature'=>30],$now),'Invalid disabled-room setpoint accepted');
$plan=R::prepareUpdate($r,$off,'configuration',['revision'=>1,'target_temperature'=>22],$now);ok($plan['settings']['mode']==='manual'&&$plan['command'],'Advanced setpoint edit switches to manual');

$p=R::project($r,$s,['status'=>'verified'],$now);ok($p['measurements']['temperature']['source_types']===['cloud','channel'],'Combined provenance reflects actual fresh sources');ok($p['temperature']===19.6&&$p['humidity']===52.0&&$p['air_quality']===730.0,'Room aggregates measurements');ok($p['heating_demand']===0.0&&$p['heating_demand_source']==='d1','Zero wins priority');ok($p['power_demand']===60&&$p['demand_valid'],'Existing independent demand calculation');ok($p['valid_until_unix']===$now+290,'Oldest observation expiry');
$hapInv=$inv;$hapInv['homes'][0]['zones'][0]['temperature_source']='hap';$hapRoom=R::candidates($doc,$hapInv,[],$local,[],$now)[$rid];$hapSettings=$s;$hapSettings['sources']['temperature']=['zone:'.$a['id']];ok(R::project($hapRoom,$hapSettings,[],$now)['measurements']['temperature']['source_types']===['hap'],'HAP zone observation is labelled HAP');
foreach(['highest','latest'] as $method){$alt=$s;$alt['aggregation']['temperature']=$method;ok(R::project($r,$alt,[],$now)['temperature']===20.2,$method);}
$alt=$s;$alt['priority']=['d3','d1'];ok(R::project($r,$alt,[],$now)['heating_demand']===85.0,'Ordered priority');
$stale=$r;$stale['zones'][$a['id']]['heating_demand_at']=gmdate('c',$now-301);ok(R::project($stale,$s,[],$now)['heating_demand']===85.0,'Priority fallback');
$stale=$r;foreach($stale['sources']['temperature'] as &$v)$v['observed_at']=$now-301;unset($v);$p=R::project($stale,$s,[],$now);ok(!$p['demand_valid']&&$p['power_demand']===null&&$p['valid_until_unix']===null,'Stale data fails closed');
$future=$r;foreach($future['sources']['temperature'] as &$v)$v['observed_at']=$now+1;unset($v);ok(!R::project($future,$s,[],$now)['demand_valid'],'Future samples rejected');
ok(R::settings([])['enabled']&&R::settings([])['demand_strategy']==='calculated'&&R::settings([])['temperature_correction']===0.0,'New rooms default to enabled calculated demand without correction');ok(!R::project($r,R::settings([]),[],$now)['demand_valid'],'Unconfigured room fails closed');ok(!R::project($r,$s,['status'=>'unconfirmed'],$now)['demand_valid'],'Unconfirmed actuator withholding');
$alt=$s;$alt['mode']='off';ok(R::project($r,$alt,[],$now)['power_demand']===0,'Off valid zero');$alt['mode']='timer';$alt['timer_until']=$now-1;$alt['setpoint_devices']=[];ok(R::project($r,$alt,[],$now)['mode']==='OFF','Local timer expires off');
$alt=$s;$alt['sources']['temperature']=['channel:temp'];$alt['priority']=[];$alt['setpoint_devices']=[];ok(R::project($r,$alt,[],$now)['power_demand']===30,'Sensor-only room controls independent of Tado');
$alt['target_temperature']=20;ok(R::project($r,$alt,[],$now)['power_demand']===0,'Warm room stops demand');
$alt['sources']['temperature']=['unknown'];reject(fn()=>R::validateSelection($r,$alt),'Unknown source accepted');reject(fn()=>R::settings(['target_temperature'=>30]),'Unsafe target accepted');reject(fn()=>R::settings(['comfort_minimum'=>23,'maximum_setpoint'=>20]),'Reversed bounds accepted');
$shared=$doc;$shared['links'][]=$l('6','d1',$other);$conflict=R::candidates($shared,$inv,[],$local,[],$now)[$rid];reject(fn()=>R::targets($conflict,$s),'Shared zone control accepted');
putenv('CLIMATE_ENVIRONMENT=beta');ok(!R::physicalAllowed(['physical_control'=>['enabled'=>true,'beta_room_setpoints'=>true]]),'Beta never authorizes equipment actuation');ok(!Climate\Control::roomSetpointsEnabled([])&&!Climate\Control::roomSetpointsEnabled(['physical_control'=>['enabled'=>true,'beta_room_setpoints'=>1]])&&Climate\Control::roomSetpointsEnabled(['physical_control'=>['enabled'=>false,'beta_room_setpoints'=>true]]),'Explicit boolean beta manual thermostat opt-in only');ok(!Climate\Control::enabled(['physical_control'=>['enabled'=>true,'beta_room_setpoints'=>true]]),'Legacy physical control remains blocked');putenv('CLIMATE_ENVIRONMENT=production');ok(!R::physicalAllowed([])&&R::physicalAllowed(['physical_control'=>['enabled'=>true]]),'Explicit production opt-in');putenv('CLIMATE_ENVIRONMENT');
$p=R::project($r,$s,['status'=>'verified'],$now);$rows=[];for($i=0;$i<5;$i++)$rows[]=$p+['sample_at'=>$now-300+$i*60];$report=R::report($rows,$p,$s,$now-300,$now);ok(count($report['points'])===5&&isset($report['regulation'],$report['metrics'],$report['temperature_forecast']),'Compatible room graph and performance report');
// Shelly Wall Display user fixture, no Tado account or zone required for selection.
$raw=json_decode('{"temperature:0":{"id":0,"tC":20.5,"tF":69},"humidity:0":{"id":0,"rh":43.1},"illuminance:0":{"id":0,"lux":5,"illumination":"dark"},"switch:0":{"id":0,"output":false,"source":"THERMOSTAT"},"thermostat:0":{"id":0,"enable":true,"target_C":20,"target_F":68,"current_C":20.5,"current_F":69,"output":false,"errors":[],"schedules":{"enable":false}}}',true,32,JSON_THROW_ON_ERROR);
$cap=Climate\LocalProviders::shellyThermostat($raw);ok($cap['control_supported']&&$cap['target_temperature']===20.0&&$cap['thermostat_output']===false,'Enabled Shelly capability and boolean output');
$ld=$local;$ld[0]+=['local_provider'=>'shelly','provider_account_id'=>'7','thermostat'=>$cap+['observed_at'=>$now-1,'provider_enabled'=>true]];
$unique=$doc;$unique['links']=array_values(array_filter($doc['links'],fn($l)=>$l['id']!=='5'));
$rr=R::candidates($unique,$inv,[],$ld,[],$now)[$rid];ok($rr['thermostats']['s']['control_supported']&&$rr['thermostats']['s']['provider']==='shelly','Shelly can be selected independently of Cloud');
$ss=$s;$ss['priority']=['s','d3'];$ss['setpoint_devices']=['s','d1','d2'];R::validateSelection($rr,$ss);ok(R::targets($rr,$ss)===['shelly:s',$a['id']],'Mixed targets deduplicate Tado zones, retain Shelly');
$pp=R::project($rr,$ss,['status'=>'verified'],$now);ok($pp['heating_demand']===null&&$pp['thermostat_output']===false&&$pp['heating_demand_source']==='s'&&$pp['power_demand']===60,'Binary output not converted to percentage');
$rr['thermostats']['s']['observed_at']=$now-301;$pp=R::project($rr,$ss,['status'=>'verified'],$now);ok($pp['heating_demand']===85.0&&$pp['thermostat_output']===null,'Stale Shelly falls back to fresh Tado');
$ambiguous=R::candidates($doc,$inv,[],$ld,[],$now)[$rid];reject(fn()=>R::targets($ambiguous,$ss),'Shared Shelly target accepted');
$duplicate=R::candidates($unique,$inv,[],[$ld[0],$ld[0]],[],$now)[$rid];ok(!isset($duplicate['thermostats']['s']),'Duplicate local identity not controllable');
$disabled=$raw;$disabled['thermostat:0']['enable']=false;ok(Climate\LocalProviders::shellyThermostat($disabled)===null,'Disabled thermostat not detected as active');
$scheduled=$raw;$scheduled['thermostat:0']['schedules']['enable']=true;ok(!Climate\LocalProviders::shellyThermostat($scheduled)['control_supported'],'Active local schedules are not overwritten');
$bad=$raw;$bad['thermostat:0']['errors']=['fault'];ok(!Climate\LocalProviders::shellyThermostat($bad)['control_supported'],'Faulted thermostat cannot be written');
$multi=$raw;$multi['thermostat:1']=$raw['thermostat:0'];ok(Climate\LocalProviders::shellyThermostat($multi)===null,'Ambiguous multiple thermostat components not guessed');
putenv('CLIMATE_ENVIRONMENT=beta');$db=new class extends PDO {public function __construct(){}};try{Climate\LocalProviders::setShellyTarget($db,'tenant','7','shelly1',0,21.0,['physical_control'=>['enabled'=>true]]);throw new RuntimeException('Beta write accepted');}catch(DomainException $e){ok($e->getMessage()==='Physical control disabled','Beta blocks before database or network access');}putenv('CLIMATE_ENVIRONMENT');
echo "Physical room source selection, safety, demand, synchronization targets and reporting passed\n";

// Compact list retains the safety contract and full detail is opt-in.
$full=['id'=>'test','temperature'=>20.1,'power_demand'=>null,'demand_valid'=>false,'actuation_allowed'=>false,'valid_until_unix'=>null,'sync'=>['status'=>'unconfirmed'],'measurements'=>[],'revision'=>7];
$compact=R::listResponse([$full],false)[0];
ok(array_keys($compact)===['id','temperature','power_demand','demand_valid','actuation_allowed','valid_until_unix'],'Compact list fields and null safety preserved');
ok(R::listResponse([$full],true)===[$full]&&R::listResponse([],false)===[],'Verbose list and empty inventory');
$bath=$r;$bath['sources']['temperature']['channel:temp']['value']=21.3;$bs=$s;$bs['sources']['temperature']=['channel:temp'];$bs['target_temperature']=22.0;$bs['priority']=[];$bs['setpoint_devices']=[];
$bp=R::project($bath,$bs,[],$now);ok($bp['demand_valid']&&$bp['power_demand']===25,'Bathroom valid temperature and target independently produce demand');
$bs['enabled']=false;$bd=R::project($bath,$bs,[],$now);ok(!$bd['demand_valid']&&$bd['power_demand']===null&&$bd['advisory_power_demand']===25,'Disabled room has diagnostic estimate only');
$bath['sources']['temperature']['channel:temp']['observed_at']=$now-301;ok(R::project($bath,$bs,[],$now)['advisory_power_demand']===null,'Stale temperature cannot produce advisory demand');
$otherRoom=$bp;$otherRoom['id']=$other;$otherRoom['measurements']['temperature']['value']=18.7;$otherRoom['measurements']['humidity']['value']=48;
$floors=R::floorAverages([$bp,$otherRoom],$now);ok($floors[0]['temperature']===20.0&&$floors[0]['humidity']===50.0&&$floors[0]['room_count']===2,'Floor average weights rooms equally');
$otherRoom['floor_include_temperature']=false;$otherRoom['measurements']['humidity']['valid_until']=$now-1;$floors=R::floorAverages([$bp,$otherRoom],$now);ok($floors[0]['temperature']===21.3&&$floors[0]['humidity']===52.0&&$floors[0]['temperature_room_count']===1&&$floors[0]['humidity_room_count']===1,'Floor exclusions and expiry are independent');

// Phase 3: room enablement, source strategies and independent temperature correction.
$base=R::settings(['enabled'=>true,'target_temperature'=>21,'sources'=>['temperature'=>['zone:'.$a['id'],'channel:temp']],'priority'=>['d1','d3','d2'],'prediction'=>['use_prediction'=>false]]);
foreach(['devices'=>85,'calculated'=>60,'highest'=>85,'average'=>73,'lowest'=>60] as $strategy=>$expected){
    $settings=$base;$settings['demand_strategy']=$strategy;$p=R::project($r,$settings,[],$now);
    ok($p['demand_valid']&&$p['power_demand']===$expected&&$p['calculated_demand']===60&&$p['device_demand']===85.0,'Demand strategy '.$strategy);
    ok(count($p['device_demand_sources'])===2,'Provider zone deduplication');
}
$settings=$base;$settings['enabled']=false;$p=R::project($r,$settings,[],$now);
ok(!$p['demand_valid']&&$p['power_demand']===null&&$p['calculated_demand']===60&&$p['device_demand']===85.0&&$p['measurement_valid'],'Disabled rooms retain diagnostics but do not participate in regulation');
$plan=R::prepareUpdate($r,$settings,'configuration',['revision'=>1,'enabled'=>true],$now);ok(!$plan['command'],'Enabling room demand does not issue a thermostat command');
ok(!R::settings(['enabled'=>true,'prediction'=>['demand_enabled'=>false]])['enabled'],'Legacy explicit demand opt-out preserved');
$staleDevice=$r;foreach($staleDevice['zones'] as &$z)$z['heating_demand_at']=$now-301;unset($z);
foreach(['devices','highest','average','lowest'] as $strategy){$settings=$base;$settings['demand_strategy']=$strategy;$p=R::project($staleDevice,$settings,[],$now);ok(!$p['demand_valid']&&$p['power_demand']===null&&$p['device_demand']===null&&$p['calculated_demand']===60,'Missing demand fails closed: '.$strategy);}
$settings=$base;$settings['demand_strategy']='devices';$settings['mode']='off';ok(R::project($staleDevice,$settings,[],$now)['power_demand']===0,'OFF overrides missing device demand');
$settings=$base;$settings['demand_strategy']='devices';$early=$r;$early['zones'][$b['id']]['heating_demand_at']=$now-200;ok(R::project($early,$settings,[],$now)['valid_until_unix']===$now+100,'Effective demand validity includes provider expiration');
$settings=$base;$settings['temperature_correction']=-0.2;$neg=R::project($r,$settings,[],$now);ok($neg['temperature']===19.4&&$neg['uncorrected_temperature']===19.6&&$neg['calculated_demand']===70,'Negative correction applied before calculation');
$settings['temperature_correction']=0.3;$pos=R::project($r,$settings,[],$now);ok($pos['temperature']===19.9&&$pos['calculated_demand']===45,'Positive correction applied before calculation');
ok($neg['source_signature']!==$pos['source_signature']&&$r['sources']['temperature']['channel:temp']['value']===20.2,'Correction separates forecast history without changing sensor values');
ok(R::floorAverages([$neg],$now)[0]['temperature']===19.4,'Floor uses corrected room temperature');
reject(fn()=>R::settings(['demand_strategy'=>'unknown']),'Invalid strategy accepted');reject(fn()=>R::settings(['temperature_correction'=>0.05]),'Invalid correction precision accepted');reject(fn()=>R::settings(['temperature_correction'=>6]),'Invalid correction range accepted');
ok(R::effectiveDemand('average',0.0,10.0)===5.0&&R::effectiveDemand('lowest',0.0,10.0)===0.0,'Valid zero is preserved');
echo "Phase 3 room enablement, demand strategies and correction passed\n";

// Confirmed unchanged cloud percentages participate in the device strategy, but still expire.
$confirmed=$staleDevice;foreach($confirmed['zones'] as &$z)$z['heating_demand_observed_at']=$now-20;unset($z);
$settings=$base;$settings['demand_strategy']='devices';$p=R::project($confirmed,$settings,[],$now);
ok($p['demand_valid']&&$p['device_demand']===85.0&&$p['power_demand']===85&&$p['valid_until_unix']===$now+280,'Successful observation of unchanged provider demand');
