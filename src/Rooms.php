<?php
declare(strict_types=1);
namespace Climate;

require_once __DIR__.'/Topology.php';
require_once __DIR__.'/LocalProviders.php';
require_once __DIR__.'/HapConnections.php';
require_once __DIR__.'/Accounts.php';
require_once __DIR__.'/Inventory.php';
require_once __DIR__.'/PredictionHistory.php';
require_once __DIR__.'/Monitoring.php';
require_once __DIR__.'/Regulation.php';
require_once __DIR__.'/Control.php';
require_once __DIR__.'/Audit.php';

/** A physical room is the control entity. Provider zones are only sources or actuators. */
final class Rooms
{
    const FIELDS=['temperature'=>'temperature','humidity'=>'humidity','air_quality'=>'co2'];
    const DEFAULTS=['enabled'=>true,'demand_strategy'=>'calculated','temperature_correction'=>0.0,'target_temperature'=>20.0,'mode'=>'manual','timer_until'=>null,
        'lower_tolerance'=>0.2,'upper_tolerance'=>0.2,'settling_minutes'=>30,'comfort_minimum'=>10.0,'maximum_setpoint'=>25.0,
        'max_age_seconds'=>300,'floor_include_temperature'=>true,'floor_include_humidity'=>true,'sources'=>['temperature'=>[],'humidity'=>[],'air_quality'=>[]],
        'aggregation'=>['temperature'=>'average','humidity'=>'average','air_quality'=>'average'],
        'priority'=>[],'setpoint_devices'=>[],'prediction'=>PredictionSettings::DEFAULTS];

    private static function number(mixed $v,float $min,float $max,string $key): float {
        if((!is_int($v)&&!is_float($v))||!is_finite((float)$v)||$v<$min||$v>$max)throw new \InvalidArgumentException('Invalid '.$key);
        return (float)$v;
    }
    private static function ids(mixed $v): array {
        if(!is_array($v)||!array_is_list($v)||count($v)>64)throw new \InvalidArgumentException('Invalid source or device list');
        foreach($v as $id)if(!is_string($id)||$id===''||strlen($id)>220)throw new \InvalidArgumentException('Invalid source identifier');
        if(count(array_unique($v))!==count($v))throw new \InvalidArgumentException('Duplicate selection');return $v;
    }
    public static function settings(array $body): array {
        $s=self::DEFAULTS;
        foreach($body as $k=>$v)if(!array_key_exists($k,$s))throw new \InvalidArgumentException('Unknown room setting: '.$k);
        $s=array_replace($s,$body);
        // Preserve legacy explicit demand opt-outs, without retaining a hidden second enable switch.
        if(!array_key_exists('demand_strategy',$body)&&($body['prediction']['demand_enabled']??true)===false)$s['enabled']=false;
        if(!in_array($s['demand_strategy'],['devices','calculated','highest','average','lowest'],true))throw new \InvalidArgumentException('Invalid demand strategy');
        $s['temperature_correction']=self::number($s['temperature_correction'],-5,5,'temperature_correction');
        if(abs($s['temperature_correction']*10-round($s['temperature_correction']*10))>1e-8)throw new \InvalidArgumentException('Temperature correction must be in 0.1°C steps');
        if(!is_bool($s['floor_include_temperature'])||!is_bool($s['floor_include_humidity']))throw new \InvalidArgumentException('Invalid floor contribution');
        if(!is_bool($s['enabled'])||!in_array($s['mode'],['manual','schedule','off','timer'],true))throw new \InvalidArgumentException('Invalid room mode');
        if($s['timer_until']!==null&&(!is_int($s['timer_until'])||$s['timer_until']<1))throw new \InvalidArgumentException('Invalid timer');
        if($s['mode']==='timer'&&$s['timer_until']===null)throw new \InvalidArgumentException('Missing timer');
        if($s['mode']!=='timer')$s['timer_until']=null;
        foreach(['comfort_minimum'=>[5,25],'maximum_setpoint'=>[5,25],'target_temperature'=>[5,25],'lower_tolerance'=>[0,5],'upper_tolerance'=>[0,5]] as $k=>[$lo,$hi])$s[$k]=self::number($s[$k],$lo,$hi,$k);
        if($s['comfort_minimum']>$s['maximum_setpoint']||$s['target_temperature']<$s['comfort_minimum']||$s['target_temperature']>$s['maximum_setpoint']||abs($s['target_temperature']*10-round($s['target_temperature']*10))>1e-8)throw new \InvalidArgumentException('Setpoint must be within room limits, in 0.1°C steps');
        foreach(['settling_minutes'=>[0,1440],'max_age_seconds'=>[30,3600]] as $k=>[$lo,$hi])if(!is_int($s[$k])||$s[$k]<$lo||$s[$k]>$hi)throw new \InvalidArgumentException('Invalid '.$k);
        foreach(['sources','aggregation'] as $k)if(!is_array($s[$k])||array_diff(array_keys($s[$k]),array_keys(self::FIELDS)))throw new \InvalidArgumentException('Invalid '.$k);
        foreach(self::FIELDS as $k=>$quantity){$s['sources'][$k]=self::ids($s['sources'][$k]??[]);$a=$s['aggregation'][$k]??'average';if(!in_array($a,['average','highest','latest'],true))throw new \InvalidArgumentException('Invalid aggregation');$s['aggregation'][$k]=$a;}
        foreach(['priority','setpoint_devices'] as $k)$s[$k]=self::ids($s[$k]);
        if(!is_array($s['prediction']))throw new \InvalidArgumentException('Invalid prediction settings');$s['prediction']=PredictionSettings::validate($s['prediction']);$s['prediction']['demand_enabled']=true;
        return $s;
    }
    private static function stamp(mixed $v): ?int { if(is_int($v))return $v>0?$v:null;if(!is_string($v)||$v==='')return null;$at=strtotime($v);return $at===false?null:$at; }
    private static function source(string $id,string $name,mixed $v,mixed $at,bool $available,int $age=300,array $extra=[]): array {
        return ['id'=>$id,'name'=>$name,'value'=>is_numeric($v)&&is_finite((float)$v)?(float)$v:null,'observed_at'=>self::stamp($at),'available'=>$available,'max_age_seconds'=>$age]+$extra;
    }
    /** Build candidates only from explicit physical room assignments. Cloud zone measurements are labelled as zone-level. */
    public static function candidates(array $doc,array $inventory,array $hap,array $local,array $channels,int $now): array {
        $layout=TopologyLayout::view($doc,array_merge(Topology::discovery($inventory['homes'],$hap,$now),$local),$channels);
        $normalized=TopologyLayout::normalize($doc);$nodes=array_column($normalized['nodes'],null,'id');$rooms=[];$zones=[];$zoneRooms=[];$deviceZones=[];$deviceBySerial=[];$localCounts=array_count_values(array_filter(array_column($local,'serial'),'is_string'));
        foreach($inventory['homes'] as $h){foreach($h['zones']??[] as $z)$zones[$z['id']]=$z+['cache_at'=>(int)($h['cache_at']??0),'provider_enabled'=>$h['provider_enabled']??true];
            foreach($h['devices']??[] as $d)if(is_string($d['serial']??null)){$deviceBySerial[$d['serial']][]=$d;foreach($d['zones']??[] as $z)$deviceZones[$d['serial']][$z['id']]=true;}}
        foreach($layout['nodes'] as $n)if($n['type']==='room'){$floor=$nodes[$n['parent']]??[];$home=$nodes[$floor['parent']??$n['parent']]??[];$rooms[$n['id']]=['id'=>$n['id'],'name'=>$n['name'],'home'=>$home['name']??null,'home_id'=>$home['id']??null,'floor'=>($floor['type']??null)==='floor'?($floor['name']??null):null,'floor_id'=>($floor['type']??null)==='floor'?($floor['id']??null):null,'sources'=>array_fill_keys(array_keys(self::FIELDS),[]),'thermostats'=>[],'zones'=>[],'assigned_device_ids'=>[]];}
        foreach($layout['devices'] as $d)foreach($d['assignments'] as $rid)if(isset($rooms[$rid]))foreach(array_keys($deviceZones[$d['serial']??'']??[]) as $zid)$zoneRooms[$zid][$rid]=true;
        // Explicit legacy zone -> room links are retained by topology normalization.
        foreach($normalized['links'] as $l)if($l['kind']==='serves'&&isset($rooms[$l['to']])&&str_starts_with($nodes[$l['from']]['source']??'','tado-zone:')){$zid=substr($nodes[$l['from']]['source'],10);if(isset($zones[$zid]))$zoneRooms[$zid][$l['to']]=true;}
        foreach($zoneRooms as $zid=>$assigned)foreach(array_keys($assigned) as $rid){if(!isset($zones[$zid]))continue;$z=$zones[$zid];$rooms[$rid]['zones'][$zid]=$z;
            foreach(['temperature','humidity'] as $f){$localSource=($z[$f.'_source']??'')==='hap';$available=empty($z[$f.'_retained'])&&($localSource||(($z['provider_enabled']??true)&&($z['connectivity']??null)==='ONLINE'&&empty($z['data_stale'])));$rooms[$rid]['sources'][$f]['zone:'.$zid]=self::source('zone:'.$zid,'Tado zone · '.$z['name'].($localSource?' (HAP)':' (Cloud)'),$z[$f]??null,$z[$f.'_at']??null,$available,300,['zone_id'=>$zid,'source_type'=>$localSource?'hap':'cloud']);}}
        foreach($layout['devices'] as $d){$serial=$d['serial']??null;if(!$serial)continue;$assigned=array_values(array_filter($d['assignments'],static fn($id)=>isset($rooms[$id])));
            foreach($assigned as $rid){$r=&$rooms[$rid];$r['assigned_device_ids'][]=$d['id'];$members=array_keys($deviceZones[$serial]??[]);
                $cloud=$deviceBySerial[$serial]??[];
                $validZones=array_values(array_filter($members,static fn($id)=>isset($zones[$id])&&($zones[$id]['type']??null)==='HEATING'));
                // No guesses for ambiguous provider membership or a zone serving another physical room.
                if(count($cloud)===1&&count($validZones)===1&&preg_match('/^(SU|ST|RU|VA|SRT)/',(string)($cloud[0]['type']??''))){$zid=$validZones[0];$z=$zones[$zid];$r['thermostats'][$d['id']]=['id'=>$d['id'],'name'=>$d['name'],'zone_id'=>$zid,'zone_name'=>$z['name'],'control_supported'=>count($assigned)===1&&count($zoneRooms[$zid]??[])===1&&($z['provider_enabled']??true),'provider'=>'tado','control_reason'=>count($assigned)!==1||count($zoneRooms[$zid]??[])!==1?'Shared across physical rooms':(!(bool)($z['provider_enabled']??true)?'Provider disabled':null),'online'=>($z['connectivity']??null)==='ONLINE'&&($z['provider_enabled']??true)];}
                if(($d['local_provider']??null)==='shelly'&&is_array($d['thermostat']??null)&&($localCounts[$serial]??0)===1){$cap=$d['thermostat'];$r['thermostats'][$d['id']]=['id'=>$d['id'],'name'=>$d['name'],'provider'=>'shelly','zone_id'=>null,'zone_name'=>'Shelly · Local API','account_id'=>$d['provider_account_id'],'device_key'=>$serial,'component_id'=>$cap['component_id'],'thermostat_output'=>$cap['thermostat_output'],'observed_at'=>$cap['observed_at'],'control_supported'=>count($assigned)===1&&$cap['control_supported']&&$cap['provider_enabled'],'control_reason'=>count($assigned)!==1?'Shared across physical rooms':(!$cap['provider_enabled']?'Provider disabled':(!$cap['control_supported']?'Thermostat error, invalid setpoint or active device schedule':null)),'online'=>!empty($d['fresh'])];}
                if(!empty($d['hap'])){
                    // Integrated devices must use the conflict-checked Cloud/HAP merge, not a raw bridge winner.
                    $observation=$cloud? (count($cloud)===1?($cloud[0]['hap']??[]):[]) : $d;
                    foreach(['temperature','humidity'] as $f)$r['sources'][$f]['device:'.$d['id']]=self::source('device:'.$d['id'],$d['name'].' · HAP',$observation[$f]??null,$observation['field_observed_at'][$f]??$observation['observed_at']??null,!empty($observation)&&!empty($d['fresh'])&&empty($d['missing']),300,['device_id'=>$d['id'],'zone_ids'=>$members,'source_type'=>'hap']);
                }
                foreach($d['metrics']??[] as $c){$field=array_search($c['quantity']??null,self::FIELDS,true);if($field===false)continue;
                    $role=$c['configured_role']??$c['measurement_role']??'';if($role!==''&&!in_array($role,['room_temperature','room_humidity','air_co2'],true))continue;
                    if($field==='temperature'&&preg_match('/(?:setpoint|target)/i',($c['component_key']??'').' '.($c['name']??'')))continue;
                    $key='channel:'.$c['id'];$r['sources'][$field][$key]=self::source($key,$d['name'].' · '.$c['name'],$c['latest_value']??null,$c['observed_at']??null,!empty($d['fresh']),(int)$c['max_age_seconds'],['device_id'=>$d['id'],'source_type'=>'channel']);}
                unset($r);
            }
        }
        // Explicit room measurement channels, including externally ingested channels. Local channels must still belong to an active device.
        $byChannel=array_column($channels,null,'id');$localChannels=[];foreach($local as $d)foreach($d['metrics']??[] as $c)$localChannels[$c['id']]=[$d,$c];foreach($normalized['links'] as $l){if($l['kind']!=='channel'||!isset($rooms[$l['to']],$byChannel[$l['from']]))continue;$c=$byChannel[$l['from']];$f=['room_temperature'=>'temperature','room_humidity'=>'humidity','air_co2'=>'air_quality'][$l['role']]??null;
            if(!$f||$c['quantity']!==self::FIELDS[$f])continue;
            $available=true;if(in_array($c['provider'],['http_api','shelly','homey_p1'],true)){
                if(!isset($localChannels[$c['id']]))continue;[$device,$metric]=$localChannels[$c['id']];$role=$metric['configured_role']??'';if($role!==''&&$role!==$l['role'])continue;
                if($f==='temperature'&&preg_match('/(?:setpoint|target)/i',($c['component_key']??'').' '.($c['name']??'')))continue;$available=!empty($device['fresh']);
            }
            $key='channel:'.$c['id'];$rooms[$l['to']]['sources'][$f][$key]=self::source($key,$c['name'],$c['latest_value'],$c['observed_at'],$available,min((int)$c['max_age_seconds'],(int)($l['max_age_seconds']??$c['max_age_seconds'])),['source_type'=>'channel']);}
        return $rooms;
    }
    public static function validateSelection(array $r,array $s,bool $allowUnavailable=false): void {
        // An enabled but unconfigured room has unavailable demand, not an unsafe default value.
        foreach(self::FIELDS as $f=>$quantity){$zoneIds=[];$deviceZones=[];foreach($s['sources'][$f] as $id){$c=$r['sources'][$f][$id]??null;if(!$c){if($allowUnavailable&&str_starts_with($id,'device:')&&in_array(substr($id,7),$r['assigned_device_ids'],true))continue;throw new \InvalidArgumentException('Source is not assigned to this room: '.$id);}if(isset($c['zone_id']))$zoneIds[]=$c['zone_id'];$deviceZones=array_merge($deviceZones,$c['zone_ids']??[]);}if(array_intersect($zoneIds,$deviceZones))throw new \InvalidArgumentException('Select either the Tado zone or its physical HAP sensor, not both');}
        foreach(['priority','setpoint_devices'] as $field)foreach($s[$field] as $id){$d=$r['thermostats'][$id]??null;if(!$d||($field==='setpoint_devices'&&!$d['control_supported']))throw new \InvalidArgumentException('Unsupported or ambiguous thermostat assignment: '.$id);}
    }
    public static function aggregate(array $candidates,array $selected,string $method,int $age,int $now,string $field): array {
        $valid=[];foreach($selected as $id){$c=$candidates[$id]??null;if(!$c||!$c['available']||$c['observed_at']===null||$c['observed_at']>$now||$c['value']===null)continue;
            $expiry=$c['observed_at']+min($age,$c['max_age_seconds']);if($expiry<=$now)continue;
            [$min,$max]=match($field){'temperature'=>[-30,60],'humidity'=>[0,100],default=>[0,100000]};if($c['value']<$min||$c['value']>$max)continue;
            $valid[]=$c+['valid_until'=>$expiry];}
        if(!$valid)return ['value'=>null,'observed_at'=>null,'valid_until'=>null,'sources'=>[],'source_types'=>[]];
        if($method==='latest'){usort($valid,static fn($a,$b)=>($b['observed_at']<=>$a['observed_at'])?:strcmp($a['id'],$b['id']));$valid=[$valid[0]];}
        $values=array_column($valid,'value');$value=$method==='highest'?max($values):array_sum($values)/count($values);
        return ['value'=>round($value,3),'observed_at'=>min(array_column($valid,'observed_at')),'valid_until'=>min(array_column($valid,'valid_until')),'sources'=>array_column($valid,'id'),'source_types'=>array_values(array_unique(array_map(static fn($c)=>$c['source_type']??'channel',$valid)))];
    }
    private static function zoneFresh(array $z,int $now,int $age): bool {
        $at=$z['cache_at']??0;return ($z['provider_enabled']??true)&&($z['connectivity']??null)==='ONLINE'&&$at>0&&$at<=$now&&$at+$age>$now;
    }
    /** Provider percentages are zone observations, not additive per-device outputs. */
    public static function deviceDemand(array $r,int $now,int $age): array {
        $values=[];$expiries=[];$observations=[];
        foreach($r['thermostats'] as $d){
            // Shared/ambiguous assignments, binary Shelly outputs and unavailable providers do not supply a room percentage.
            if(($d['provider']??'tado')!=='tado'||empty($d['control_supported']))continue;
            $id=$d['zone_id']??null;$z=$id!==null?($r['zones'][$id]??null):null;
            if(!$z||isset($values[$id])||!self::zoneFresh($z,$now,$age)||!empty($z['data_stale']))continue;
            $at=Inventory::demandObservation($z,$now,$age);$v=$z['heating_demand']??null;
            if($at===null||$at>$now||$at+$age<=$now||!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>100)continue;
            $values[$id]=(float)$v;$observations[]=$at;$expiries[]=min($at+$age,$z['cache_at']+$age);
        }
        return ['value'=>$values?max($values):null,'observed_at'=>$observations?min($observations):null,'valid_until'=>$expiries?min($expiries):null,'sources'=>array_keys($values)];
    }
    public static function effectiveDemand(string $strategy,?float $device,?float $calculated): ?float {
        if($strategy==='devices')return $device;
        if($strategy==='calculated')return $calculated;
        // A combined strategy needs both valid inputs; never substitute zero for missing data.
        if($device===null||$calculated===null)return null;
        return match($strategy){'highest'=>max($device,$calculated),'lowest'=>min($device,$calculated),'average'=>($device+$calculated)/2,default=>null};
    }
    public static function project(array $r,array $s,array $sync,int $now,array $history=[]): array {
        $measured=[];foreach(self::FIELDS as $f=>$quantity)$measured[$f]=self::aggregate($r['sources'][$f],$s['sources'][$f],$s['aggregation'][$f],$s['max_age_seconds'],$now,$f);
        $correction=$s['temperature_correction']??0.0;
        $uncorrected=$measured['temperature']['value'];
        if($uncorrected!==null){$corrected=round($uncorrected+$correction,3);$measured['temperature']['value']=$corrected>=-30&&$corrected<=60?$corrected:null;}
        $measured['temperature']['uncorrected_value']=$uncorrected;$measured['temperature']['correction']=$correction;
        $strategy=$s['demand_strategy']??'calculated';$device=self::deviceDemand($r,$now,$s['max_age_seconds']);
        $mode=$s['mode'];if($mode==='timer'&&$s['timer_until']<=$now)$mode=$s['setpoint_devices']?'schedule':'off';
        $target=$s['target_temperature'];$scheduleZone=null;$reported=null;$reportedFrom=null;$demandAt=null;$seen=[];$reportedActive=null;
        foreach($s['priority'] as $id){$d=$r['thermostats'][$id]??null;if(($d['provider']??null)==='shelly'){if($reportedFrom===null&&!empty($d['online'])&&is_bool($d['thermostat_output'])&&$d['observed_at']>0&&$d['observed_at']<=$now&&$d['observed_at']+$s['max_age_seconds']>$now){$reportedActive=$d['thermostat_output'];$reportedFrom=$id;$demandAt=$d['observed_at'];}continue;}$z=$d?$r['zones'][$d['zone_id']]??null:null;if(!$z||isset($seen[$z['id']])||!self::zoneFresh($z,$now,$s['max_age_seconds']))continue;$seen[$z['id']]=true;
            if($scheduleZone===null&&$d['control_supported']&&($z['overlay_type']??null)===null&&in_array($z['power']??null,['ON','OFF'],true)&&(($z['power']==='OFF')||is_numeric($z['target_temperature']??null)))$scheduleZone=$z;
            $at=Inventory::demandObservation($z,$now,$s['max_age_seconds']);$v=$z['heating_demand']??null;
            if($reportedFrom===null&&$at!==null&&$at<=$now&&$at+$s['max_age_seconds']>$now&&is_numeric($v)&&is_finite((float)$v)&&$v>=0&&$v<=100){$reported=(float)$v;$reportedFrom=$id;$demandAt=$at;}}
        $effectiveOff=$mode==='off';$targetExpiry=null;
        if($mode==='schedule'){
            $target=null;if($scheduleZone){$targetExpiry=$scheduleZone['cache_at']+$s['max_age_seconds'];$effectiveOff=$scheduleZone['power']==='OFF';if(!$effectiveOff&&is_numeric($scheduleZone['target_temperature'])){$v=(float)$scheduleZone['target_temperature'];if(is_finite($v)&&$v>=$s['comfort_minimum']&&$v<=$s['maximum_setpoint'])$target=$v;}}
        }
        $t=$measured['temperature'];$validUntil=$t['valid_until'];if($targetExpiry!==null&&$validUntil!==null)$validUntil=min($validUntil,$targetExpiry);
        if($mode==='timer'&&$validUntil!==null)$validUntil=min($validUntil,$s['timer_until']);
        $syncOk=in_array($sync['status']??'not_requested',['not_requested','not_required','verified','physical_control_disabled'],true);
        $selectionOk=true;try{self::validateSelection($r,$s,true);}catch(\InvalidArgumentException $e){$selectionOk=false;}
        $reason= !$s['enabled']?'room_disabled':(!$selectionOk?'invalid_source_or_actuator_selection':(!$syncOk?'setpoint_sync_unconfirmed':($t['value']===null?'temperature_unavailable':((!$effectiveOff&&$target===null)?'setpoint_unavailable':null))));
        $signatureFields=[$s['sources']['temperature'],$s['aggregation']['temperature'],$t['sources']];
        if((float)$correction!==0.0)$signatureFields[]=['temperature_correction'=>$correction];
        $signature=hash('sha256',json_encode($signatureFields,JSON_THROW_ON_ERROR));
        $zone=['temperature'=>$t['value'],'temperature_at'=>$t['observed_at']?gmdate('c',$t['observed_at']):null,'target_temperature'=>$target,'power'=>$effectiveOff?'OFF':'ON','connectivity'=>$t['value']===null?'OFFLINE':'ONLINE','temperature_source'=>'room'];
        $samples=[];foreach($history as $p){if(($p['source_signature']??null)!==$signature||empty($p['measurement_valid']??$p['demand_valid'])||!isset($p['observed_at_unix'])){$samples[$p['sample_at']??0]=[];continue;}$samples[$p['observed_at_unix']]=['temperature'=>$p['temperature'],'temperature_at'=>gmdate('c',$p['observed_at_unix']),'target_temperature'=>$p['target_temperature'],'power'=>$p['power'],'connectivity'=>'ONLINE'];}
        $prediction=$s['prediction'];$prediction['demand_enabled']=true;$prediction['gap_minutes']=min($prediction['gap_minutes'],max(1,(int)ceil($s['max_age_seconds']/60)));
        if($validUntil!==null&&$t['observed_at']!==null)$validUntil=min($validUntil,$t['observed_at']+$prediction['gap_minutes']*60);
        $forecast=Forecast::estimate($samples,$zone,$t['observed_at']??0,$now,$prediction);
        $enriched=PredictionHistory::enrich($zone,$forecast,$prediction,$s['lower_tolerance'],$now,$now);
        $measurementValid=$selectionOk&&$t['value']!==null&&($effectiveOff||$target!==null)&&$validUntil!==null&&$validUntil>$now;
        $calculated=$measurementValid?$enriched['power_demand']:null;
        if($calculated!==null&&!$effectiveOff&&$target!==null&&$t['value']>$target+$s['upper_tolerance']){$calculated=0;$enriched['power_demand_details']['upper_tolerance_guard']=true;}
        $selected=self::effectiveDemand($strategy,$device['value'],$calculated!==null?(float)$calculated:null);
        // OFF remains a valid zero, regardless of demand strategy, with all room safety checks intact.
        if($effectiveOff&&$measurementValid)$selected=0.0;
        $effectiveUntil=$validUntil;
        if(!$effectiveOff&&$strategy!=='calculated')$effectiveUntil=$effectiveUntil!==null&&$device['valid_until']!==null?min($effectiveUntil,$device['valid_until']):null;
        if($reason===null&&(!$measurementValid||$selected===null||$effectiveUntil===null||$effectiveUntil<=$now))$reason=$strategy!=='calculated'&&!$effectiveOff&&$device['value']===null?'device_demand_unavailable':'calculation_unavailable';
        $power=$reason===null?(int)round($selected):null;
        $advisory=$reason==='room_disabled'&&$measurementValid&&$syncOk&&$selected!==null&&$effectiveUntil!==null&&$effectiveUntil>$now?(int)round($selected):null;
        $enriched['power_demand_details']['strategy']=$strategy;
        $enriched['power_demand_details']['calculated_demand']=$calculated;
        $enriched['power_demand_details']['device_demand']=$device['value'];
        $enriched['power_demand_details']['power_demand']=$power;
        $enriched['power_demand_details']['advisory_power_demand']=$advisory;
        if(!$measurementValid){foreach(['current_demand','predicted_demand'] as $key)$enriched['power_demand_details'][$key]=null;foreach($enriched['temperature_forecast']['hours'] as &$point)$point['power_demand']=null;unset($point);}
        return ['id'=>$r['id'],'name'=>$r['name'],'home'=>$r['home'],'home_id'=>$r['home_id'],'floor'=>$r['floor'],'floor_id'=>$r['floor_id'],
            'temperature'=>$t['value'],'uncorrected_temperature'=>$uncorrected,'temperature_correction'=>$correction,'target_temperature'=>$target,'humidity'=>$measured['humidity']['value'],'air_quality'=>$measured['air_quality']['value'],'air_quality_unit'=>'ppm',
            'mode'=>strtoupper($mode),'power'=>$effectiveOff?'OFF':'ON','heating_demand'=>$reported,'heating_demand_source'=>$reportedFrom,'heating_demand_at'=>$demandAt,'thermostat_output'=>$reportedActive,
            'enabled'=>$s['enabled'],'demand_strategy'=>$strategy,'device_demand'=>$device['value'],'device_demand_sources'=>$device['sources'],'device_demand_at'=>$device['observed_at'],'calculated_demand'=>$calculated,'measurement_valid'=>$measurementValid,'power_demand'=>$power,'predicted_power_demand'=>$reason===null?$enriched['power_demand_details']['predicted_demand']:null,'power_demand_details'=>$enriched['power_demand_details'],
            'demand_valid'=>$reason===null,'demand_reason'=>$reason,'advisory_power_demand'=>$advisory,'floor_include_temperature'=>$s['floor_include_temperature'],'floor_include_humidity'=>$s['floor_include_humidity'],'online'=>$t['value']!==null,'observed_at'=>$t['observed_at']?gmdate('c',$t['observed_at']):null,'observed_at_unix'=>$t['observed_at'],
            'valid_until'=>$reason===null&&$effectiveUntil!==null?gmdate('c',$effectiveUntil):null,'valid_until_unix'=>$reason===null?$effectiveUntil:null,'calculated_at'=>$now,'measurements'=>$measured,
            'temperature_forecast'=>$enriched['temperature_forecast'],'source_signature'=>$signature,'sync'=>$sync];
    }
    public static function context(\PDO $db,string $tenant,int $now): array {
        $inv=Accounts::inventory($db,$tenant);$hap=HapConnections::scope($inv['homes'],HapInventory::snapshots(Accounts::rows($db,$tenant),$tenant));
        $inv=HapInventory::merge($inv,$hap,$now,true);
        return self::candidates(Topology::read($db,$tenant),$inv,$hap,LocalProviders::devices($db,$tenant,false),Measurements::channels($db,$tenant),$now);
    }
    public static function readSettings(\PDO $db,string $tenant): array {
        $q=$db->prepare('SELECT room_id,revision,settings_json,sync_json FROM room_control_settings WHERE tenant_id=?');$q->execute([$tenant]);$out=[];
        foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)$out[$row['room_id']]=['revision'=>(int)$row['revision'],'settings'=>self::settings(json_decode($row['settings_json'],true,32,JSON_THROW_ON_ERROR)),'sync'=>json_decode($row['sync_json'],true,32,JSON_THROW_ON_ERROR)];return $out;
    }
    private static function stored(array $all,string $id): array {return $all[$id]??['revision'=>0,'settings'=>self::DEFAULTS,'sync'=>['status'=>'not_requested']];}
    private static function samples(\PDO $db,string $tenant,int $start,int $end,?string $id=null): array {
        $sql='SELECT room_id,observed_at,sample_json FROM room_control_samples WHERE tenant_id=? AND observed_at BETWEEN ? AND ?';$params=[$tenant,$start,$end];if($id!==null){$sql.=' AND room_id=?';$params[]=$id;}$q=$db->prepare($sql.' ORDER BY observed_at');$q->execute($params);$out=[];
        while($row=$q->fetch(\PDO::FETCH_ASSOC))$out[$row['room_id']][]=json_decode($row['sample_json'],true,32,JSON_THROW_ON_ERROR)+['sample_at'=>(int)$row['observed_at']];return $out;
    }
    /** Stable CoCoS list projection; never omit the demand safety fields. */
    public static function listResponse(array $rooms,bool $verbose): array {
        if($verbose)return $rooms;
        $fields=array_flip(['id','name','home','home_id','floor','floor_id','temperature','uncorrected_temperature','temperature_correction','target_temperature','humidity','air_quality','air_quality_unit','mode','power','enabled','demand_strategy','device_demand','calculated_demand','heating_demand','heating_demand_source','heating_demand_at','thermostat_output','power_demand','predicted_power_demand','demand_valid','actuation_allowed','valid_until_unix']);
        return array_map(static fn(array $room): array=>array_intersect_key($room,$fields),$rooms);
    }
    public static function list(\PDO $db,string $tenant,int $now,?string $id=null): array {
        $rooms=self::context($db,$tenant,$now);$settings=self::readSettings($db,$tenant);$history=$settings?self::samples($db,$tenant,$now-21600,$now,$id):[];$out=[];
        foreach($rooms as $rid=>$r){if($id!==null&&$rid!==$id)continue;$stored=self::stored($settings,$rid);$value=self::project($r,$stored['settings'],$stored['sync'],$now,$history[$rid]??[]);$value['revision']=$stored['revision'];$value['enabled']=$stored['settings']['enabled'];$value['comfort_minimum']=$stored['settings']['comfort_minimum'];$value['maximum_setpoint']=$stored['settings']['maximum_setpoint'];$value['manual_target']=$stored['settings']['target_temperature'];$value['manual_sync_only']=false;foreach($stored['settings']['setpoint_devices'] as $did)if(($r['thermostats'][$did]['provider']??null)==='shelly')$value['manual_sync_only']=true;$value['schedule_available']=!$value['manual_sync_only']&&self::scheduleAvailable($r,$stored['settings']);$value['timer_until']=$stored['settings']['timer_until'];$out[]=$value;}
        return $out;
    }
    /** Equal weight per physical room, independent of dashboard visibility or regulation. */
    public static function floorAverages(array $rooms,int $now,array $nodes=[]): array {
        $floors=[];$byId=array_column($nodes,null,'id');
        foreach($nodes as $n)if($n['type']==='floor'){$h=$byId[$n['parent']]??[];$floors[$n['id']]=['id'=>$n['id'],'name'=>$n['name'],'home'=>$h['name']??null,'home_id'=>$h['id']??null,'room_count'=>0,'temperature_values'=>[],'humidity_values'=>[]];}
        foreach($rooms as $r){$id=$r['floor_id']??null;if(!$id)continue;
            if(!isset($floors[$id]))$floors[$id]=['id'=>$id,'name'=>$r['floor'],'home'=>$r['home'],'home_id'=>$r['home_id'],'room_count'=>0,'temperature_values'=>[],'humidity_values'=>[]];
            $floors[$id]['room_count']++;
            foreach(['temperature','humidity'] as $f){$m=$r['measurements'][$f]??[];if(($r['floor_include_'.$f]??true)&&is_numeric($m['value']??null)&&($m['observed_at']??0)>0&&$m['observed_at']<=$now&&($m['valid_until']??0)>$now)$floors[$id][$f.'_values'][]=(float)$m['value'];}
        }
        foreach($floors as &$floor)foreach(['temperature','humidity'] as $f){$v=$floor[$f.'_values'];$floor[$f]=count($v)?round(array_sum($v)/count($v),2):null;$floor[$f.'_room_count']=count($v);unset($floor[$f.'_values']);}unset($floor);
        return array_values($floors);
    }
    public static function configuration(\PDO $db,string $tenant,string $id,int $now): array {
        $rooms=self::context($db,$tenant,$now);if(!isset($rooms[$id]))throw new AccountException(404,'Room not found');$r=$rooms[$id];$stored=self::stored(self::readSettings($db,$tenant),$id);
        return $stored+['available_sources'=>array_map('array_values',$r['sources']),'thermostats'=>array_values($r['thermostats'])];
    }
    /** Resolve explicit room control targets once per provider zone. */
    public static function targets(array $r,array $s): array {
        $targets=[];foreach($s['setpoint_devices'] as $id){$d=$r['thermostats'][$id]??null;if(!$d||!$d['control_supported'])throw new \InvalidArgumentException('Setpoint target is no longer an unambiguous thermostat');$key=($d['provider']??'tado')==='shelly'?'shelly:'.$id:$d['zone_id'];$targets[$key]=$key;}return array_values($targets);
    }
    public static function physicalAllowed(array $config): bool {return Environment::name()==='production'&&($config['physical_control']['enabled']??false)===true&&Control::enabled($config);}
    public static function scheduleAvailable(array $r,array $s): bool {foreach($s['priority'] as $id){$d=$r['thermostats'][$id]??null;if($d&&($d['provider']??'tado')==='tado'&&$d['control_supported'])return true;}return false;}
    public static function lockName(string $tenant): string {return 'climate-room-'.substr(hash('sha256',Environment::name().':'.$tenant),0,40);}
    /** Prepare the logical settings and resolve independently authorized target candidates before persistence. */
    public static function prepareUpdate(array $r,array $previous,string $action,array $body,int $now): array {
        $s=$previous;
        $command=false;$override='permanent';$minutes=null;
        if($action==='configuration'){
            unset($body['revision']);if(isset($body['mode'])||array_key_exists('timer_until',$body))throw new \InvalidArgumentException('Use room mode endpoint');
            $s=self::settings(array_replace($s,$body));
            $targetChanged=$s['target_temperature']!==$previous['target_temperature'];
            if($targetChanged){$s['mode']='manual';$s['timer_until']=null;}
            $command=$targetChanged||$s['setpoint_devices']!==$previous['setpoint_devices'];
            if($command&&$s['mode']==='timer')throw new \InvalidArgumentException('End timer mode before changing control targets');
        }else{
            if(array_diff(array_keys($body),['revision','mode','temperature','override','minutes'])||($action==='setpoint'&&!array_key_exists('temperature',$body)))throw new \InvalidArgumentException('Invalid room command');
            $mode=$action==='setpoint'?'manual':($body['mode']??null);if(!in_array($mode,['manual','off','schedule','timer'],true))throw new \InvalidArgumentException('Invalid room mode');
            if(array_key_exists('temperature',$body))$s['target_temperature']=$body['temperature'];
            $override=$body['override']??'permanent';if($mode==='manual'&&$override==='timer')$mode='timer';
            if($mode==='manual'&&!in_array($override,['permanent','timer'],true))throw new \InvalidArgumentException('Use schedule mode to resume provider schedule');
            if($mode==='timer'){$minutes=$body['minutes']??null;if(!is_int($minutes)||$minutes<15||$minutes>1440||$minutes%15!==0)throw new \InvalidArgumentException('Invalid timer duration');$s['timer_until']=$now+$minutes*60;}
            $s['mode']=$mode;$s=self::settings($s);$command=true;
        }
        $manualCommand=$action!=='configuration'&&$s['mode']==='manual';
        if(!$manualCommand)self::validateSelection($r,$s);
        $targets=[];$unavailable=[];
        foreach($s['setpoint_devices'] as $did){$d=$r['thermostats'][$did]??null;if(!$d||!$d['control_supported']){$unavailable[]=$did;continue;}$key=($d['provider']??'tado')==='shelly'?'shelly:'.$did:$d['zone_id'];$targets[$key]=$key;}
        $targets=array_values($targets);
        if($s['mode']!=='manual'&&array_filter($s['setpoint_devices'],static fn($did)=>($r['thermostats'][$did]['provider']??null)==='shelly'))throw new \InvalidArgumentException('Shelly synchronization supports manual setpoints only; remove the Shelly target to use other room modes');
        if($s['mode']==='schedule'&&!self::scheduleAvailable($r,$s))throw new \InvalidArgumentException('Schedule mode requires an assigned Tado thermostat in the priority list');
        if($s['mode']==='timer'&&$targets&&!self::scheduleAvailable($r,$s))throw new \InvalidArgumentException('Timer with synchronized thermostats requires a schedule source');
        return ['settings'=>$s,'command'=>$command,'targets'=>$targets,'unavailable'=>$unavailable,'minutes'=>$minutes];
    }
    /** Room writes are local; authorized physical sync follows provider-specific, verified command paths. */
    public static function update(\PDO $db,string $tenant,string $id,string $action,array $body,array $user,array $context,array $config): array {
        $lock=self::lockName($tenant);$q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)throw new AccountException(409,'Room settings busy; retry');
        try{
            $now=time();$rooms=self::context($db,$tenant,$now);if(!isset($rooms[$id]))throw new AccountException(404,'Room not found');$r=$rooms[$id];$old=self::stored(self::readSettings($db,$tenant),$id);$s=$old['settings'];
            if(($body['revision']??null)!==$old['revision'])throw new AccountException(409,'Room settings changed; reload');
            $plan=self::prepareUpdate($r,$s,$action,$body,$now);$s=$plan['settings'];$command=$plan['command'];$targets=$plan['targets'];$unavailable=$plan['unavailable'];$minutes=$plan['minutes'];
            $physical=self::physicalAllowed($config)||($s['mode']==='manual'&&Control::roomSetpointsEnabled($config));$sync=$old['sync'];
            if($command)$sync=['status'=>!$s['setpoint_devices']?'not_required':(!$physical?'physical_control_disabled':($targets?'pending':'unconfirmed')),'results'=>array_map(static fn($did)=>['device_id'=>$did,'status'=>'unconfirmed','reason'=>'Target unavailable or ambiguous'],$unavailable)];
            elseif(!$s['setpoint_devices'])$sync=['status'=>'not_required','results'=>[]];
            $rev=$old['revision']+1;
            $db->beginTransaction();try{
                $db->prepare('INSERT INTO room_control_settings(tenant_id,room_id,revision,settings_json,sync_json) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE revision=VALUES(revision),settings_json=VALUES(settings_json),sync_json=VALUES(sync_json)')->execute([$tenant,$id,$rev,json_encode($s,JSON_THROW_ON_ERROR),json_encode($sync,JSON_THROW_ON_ERROR)]);
                Audit::record($db,$tenant,'','room',$id,'room_settings','applied',$context,$old['settings'],$s);$db->commit();
            }catch(\Throwable $e){$db->rollBack();throw $e;}
            if($command&&$physical&&$targets){
                $sync['status']=$unavailable?'unconfirmed':'verified';
                foreach($targets as $zid){try{
                    // Re-resolve the physical topology immediately before each write.
                    $fresh=self::context($db,$tenant,time());$validTarget=false;foreach($s['setpoint_devices'] as $did){$d=$fresh[$id]['thermostats'][$did]??null;if($d&&$d['control_supported']&&(($d['provider']??'tado')==='shelly'?'shelly:'.$did:$d['zone_id'])===$zid)$validTarget=true;}if(!$validTarget)throw new \DomainException('Room assignment changed');
                    if(str_starts_with($zid,'shelly:')){$d=$fresh[$id]['thermostats'][substr($zid,7)];LocalProviders::setShellyTarget($db,$tenant,$d['account_id'],$d['device_key'],$d['component_id'],$s['target_temperature'],$config);$status='verified';}else{
                    $mode=$s['mode'];$cmd=['zone_id'=>$zid,'mode'=>$mode==='timer'?'manual':$mode];if(in_array($mode,['manual','timer'],true)){$cmd['temperature']=$s['target_temperature'];$cmd['override']=$mode==='timer'?'timer':'permanent';if($mode==='timer')$cmd['minutes']=$minutes;}
                    $response=(new Tado($db,$tenant,Accounts::route($db,$tenant,$zid)))->control($zid,(string)$user['user_id'],$cmd,$context,true);$status=$response['status']==='verified'?'verified':'unconfirmed';}
                }catch(\Throwable $e){$status='unconfirmed';}
                    $names=[];foreach($s['setpoint_devices'] as $did){$d=$r['thermostats'][$did]??null;if($d&&(($d['provider']??'tado')==='shelly'?'shelly:'.$did:$d['zone_id'])===$zid)$names[]=$d['name'];}$sync['results'][]=(str_starts_with($zid,'shelly:')?['device_id'=>substr($zid,7),'provider'=>'shelly']:['zone_id'=>$zid,'provider'=>'tado'])+['status'=>$status,'name'=>implode(', ',$names)];if($status!=='verified')$sync['status']='unconfirmed';
                }
                $db->prepare('UPDATE room_control_settings SET sync_json=? WHERE tenant_id=? AND room_id=? AND revision=?')->execute([json_encode($sync,JSON_THROW_ON_ERROR),$tenant,$id,$rev]);
                Audit::record($db,$tenant,'','room',$id,'room_sync',$sync['status'],$context,null,$sync);
            }
            return ['revision'=>$rev,'settings'=>$s,'sync'=>$sync,'physical_control_enabled'=>self::physicalAllowed($config),'thermostat_sync_enabled'=>Control::roomSetpointsEnabled($config)];
        }finally{$db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
    }
    /** Called by the existing environment monitor, including local-only installations. No provider writes. */
    public static function record(\PDO $db,string $tenant,int $now): void {
        $at=$now;$insert=$db->prepare('INSERT INTO room_control_samples(tenant_id,room_id,observed_at,sample_json) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=observed_at');
        foreach(self::list($db,$tenant,$now) as $r){if((!$r['enabled']||$r['revision']===0)&&$r['temperature']===null&&$r['humidity']===null&&$r['air_quality']===null)continue;$sample=array_intersect_key($r,array_flip(['temperature','uncorrected_temperature','temperature_correction','target_temperature','humidity','air_quality','power','enabled','demand_strategy','heating_demand','device_demand','calculated_demand','power_demand','demand_valid','measurement_valid','observed_at_unix','valid_until_unix','source_signature','temperature_forecast']));
            // Store forecast history once per quarter-hour, not once per sample.
            if(intdiv($at,60)%15!==0)unset($sample['temperature_forecast']);$insert->execute([$tenant,$r['id'],$at,json_encode($sample,JSON_THROW_ON_ERROR)]);}
    }
    public static function history(\PDO $db,string $tenant,string $id,int $start,int $end): array {
        $r=self::list($db,$tenant,$end,$id)[0]??null;if(!$r)throw new AccountException(404,'Room not found');$s=self::stored(self::readSettings($db,$tenant),$id)['settings'];
        $rows=self::samples($db,$tenant,max(0,$start-14400),$end,$id)[$id]??[];
        return self::report($rows,$r,$s,$start,$end);
    }
    public static function report(array $rows,array $r,array $s,int $start,int $end): array {
        $points=[];$observed=[];$history=[];$inactive=0;
        foreach($rows as $p){foreach($p['temperature_forecast']['hours']??[] as $h)if($h['at']>=$start&&$h['at']<=$end)$history[]=$h+['calculated_at'=>$p['sample_at']];if($p['sample_at']<$start)continue;
            $at=$p['sample_at'];$t=$p['temperature'];$target=$p['target_temperature'];$active=($p['power']??null)==='ON'&&is_numeric($target)&&$target>=$s['comfort_minimum'];$valid=!empty($p['measurement_valid']??$p['demand_valid'])&&is_numeric($t)&&is_numeric($target)&&$active;
            $state=$valid?($t<$target-$s['lower_tolerance']?'below':($t>$target+$s['upper_tolerance']?'above':'in_range')):null;
            $points[]=['at'=>$at,'state'=>$state,'reason'=>!$active?'inactive':($valid?'valid':'unknown'),'temperature'=>$valid?$t:null,'target'=>$valid?$target:null,'demand'=>$p['power_demand'],'trend_temperature'=>$t,'trend_target'=>$target,'humidity'=>$p['humidity'],'trend_demand'=>array_key_exists('device_demand',$p)?$p['device_demand']:$p['heating_demand'],'trend_power_demand'=>$p['power_demand'],'calculated_demand'=>$p['calculated_demand']??null,'uncorrected_temperature'=>$p['uncorrected_temperature']??$t,'temperature_correction'=>$p['temperature_correction']??0.0,'demand_strategy'=>$p['demand_strategy']??'calculated'];$observed[]=['at'=>$at,'value'=>$state];}
        for($i=0;$i+1<count($points);$i++)if($points[$i]['reason']==='inactive'&&$points[$i+1]['reason']==='inactive'&&$points[$i+1]['at']-$points[$i]['at']<=180)$inactive+=$points[$i+1]['at']-$points[$i]['at'];
        $m=Monitoring::summarize($observed,$start,$end);$m['inactive_seconds']=$inactive;$m['unclassified_seconds']=max(0,$m['unknown_seconds']-$inactive);
        return ['points'=>$points,'metrics'=>$m,'regulation'=>Regulation::calculate($points,$start,$end,'zone',$s['settling_minutes']*60),'start'=>$start,'end'=>$end,'lower'=>$s['lower_tolerance'],'upper'=>$s['upper_tolerance'],'temperature_forecast'=>$r['temperature_forecast'],'forecast_history'=>$history];
    }
}
