<?php
declare(strict_types=1);
namespace Climate;
require_once __DIR__.'/Rooms.php';
require_once __DIR__.'/Performance.php';
require_once __DIR__.'/Tolerances.php';

/** Observations belong to one physical device, not to the room using it. */
final class DeviceHistory
{
    private static function stamp(mixed $v): ?int {if(is_int($v))return $v>0?$v:null;if(!is_string($v)||$v==='')return null;$n=strtotime($v);return $n===false?null:$n;}
    private static function fresh(mixed $v,int $now,int $age=300): bool {$at=self::stamp($v);return $at!==null&&$at<=$now&&$at+$age>$now;}
    private static function number(mixed $v,float $lo,float $hi): ?float {return is_numeric($v)&&is_finite((float)$v)&&$v>=$lo&&$v<=$hi?(float)$v:null;}
    private static function key(string $provider,string $scope,string $serial): string {return hash('sha256',json_encode([$provider,$scope,$serial],JSON_THROW_ON_ERROR));}
    /** Identity is scoped to the provider account/home. Standalone HAP uses its verified synthetic identity. */
    public static function inventory(\PDO $db,string $tenant,int $now): array {
        $inv=Accounts::inventory($db,$tenant);$hap=HapConnections::scope($inv['homes'],HapInventory::snapshots(Accounts::rows($db,$tenant),$tenant));
        $inv=HapInventory::merge($inv,$hap,$now,true);$out=[];
        foreach($inv['homes'] as $home)foreach($home['devices']??[] as $d){if(empty($d['serial']))continue;$serial=$d['serial'];$homeId=(string)$home['id'];$key=self::key('cloud',(string)($home['account_id']??'').':'.$homeId,$serial);$out[]=['key'=>$key,'serial'=>$serial,'home_id'=>$homeId,'account_id'=>null,'provider'=>'cloud','sample'=>self::cloud($d,$home,$now)];}
        foreach(HapInventory::devices($hap,$now) as $d)if(!empty($d['standalone_hap']))$out[]=['key'=>self::key('hap','',$d['serial']),'serial'=>$d['serial'],'home_id'=>null,'account_id'=>null,'provider'=>'hap','sample'=>self::hap($d,$now)];
        foreach(LocalProviders::devices($db,$tenant,false) as $d){$account=(string)$d['provider_account_id'];$out[]=['key'=>self::key($d['local_provider'],$account,$d['serial']),'serial'=>$d['serial'],'home_id'=>null,'account_id'=>$account,'provider'=>$d['local_provider'],'sample'=>self::local($d,$now)];}
        // If a provider produces duplicate identities, withhold rather than mix histories.
        $counts=array_count_values(array_column($out,'key'));return array_values(array_filter($out,static fn($d)=>$counts[$d['key']]===1));
    }
    private static function blank(): array {return ['online'=>null,'temperature'=>null,'target_temperature'=>null,'humidity'=>null,'heating_demand'=>null,'thermostat_output'=>null,'power'=>null,'temperature_source'=>null,'target_source'=>null,'demand_source'=>null,'humidity_source'=>null];}
    public static function hap(array $h,int $now): array {
        $s=self::blank();$fresh=self::fresh($h['observed_at']??null,$now)&&empty($h['missing']);$s['online']=$fresh?true:null;
        foreach(['temperature'=>[-30,60],'humidity'=>[0,100],'target_temperature'=>[5,35],'heating_demand'=>[0,100]] as $f=>[$lo,$hi])if($fresh&&self::fresh($h['field_observed_at'][$f]??$h['observed_at']??null,$now))$s[$f]=self::number($h[$f]??null,$lo,$hi);
        $state=$h['target_state']??null;if($fresh&&self::fresh($h['field_observed_at']['target_state']??$h['observed_at']??null,$now)){$s['power']=in_array($state,[1,'1'],true)?'ON':(in_array($state,[0,'0'],true)?'OFF':null);}
        $active=$h['heating_state']??null;if($fresh&&self::fresh($h['field_observed_at']['heating_state']??$h['observed_at']??null,$now)&&in_array($active,[0,1,'0','1'],true))$s['thermostat_output']=(int)$active===1;
        foreach(['temperature'=>'temperature_source','humidity'=>'humidity_source','target_temperature'=>'target_source','heating_demand'=>'demand_source'] as $f=>$label)if($s[$f]!==null)$s[$label]='Local HAP · device';
        return $s;
    }
    public static function cloud(array $d,array $home,int $now): array {
        $s=self::hap(is_array($d['hap']??null)?$d['hap']:[],$now);
        $cloudFresh=($home['provider_enabled']??true)&&empty($home['data_stale'])&&self::fresh($home['cache_at']??null,$now);
        if($s['online']!==true&&$cloudFresh&&is_bool($d['online']??null))$s['online']=$d['online'];
        // Cloud only reports the zone's shared setpoint and demand, not individual sensor values.
        // Expose the setpoint when membership is unique, explicitly labelled; never copy zone temperature or demand.
        $members=$d['zones']??[];
        if($cloudFresh&&count($members)===1&&preg_match('/^(SU|ST|RU|VA|SRT)/',(string)($d['type']??''))){foreach($home['zones']??[] as $z)if($z['id']===$members[0]['id']&&($z['connectivity']??null)==='ONLINE'&&empty($z['data_stale'])){
            if($s['target_temperature']===null&&($z['power']??null)==='ON'){$s['target_temperature']=self::number($z['target_temperature']??null,5,35);if($s['target_temperature']!==null)$s['target_source']='Tado Cloud · shared zone setpoint';}
            if($s['power']===null&&in_array($z['power']??null,['ON','OFF'],true))$s['power']=$z['power'];break;
        }}return $s;
    }
    public static function local(array $d,int $now): array {
        $s=self::blank();$s['online']=empty($d['provider_enabled'])&&isset($d['provider_enabled'])?null:(!empty($d['fresh'])?true:(!empty($d['consecutive_failures'])?false:null));
        if(!$s['online'])return $s;
        $values=['temperature'=>[],'humidity'=>[],'target_temperature'=>[],'heating_demand'=>[]];
        foreach($d['metrics']??[] as $c){if(!self::fresh($c['observed_at']??null,$now,(int)($c['max_age_seconds']??300)))continue;$field=null;
            if($c['quantity']==='temperature'){if(($d['local_provider']??'')==='http_api'&&!in_array($c['configured_role']??'', ['room_temperature','temperature','outside_temperature'],true))continue;$field=preg_match('/setpoint|target_C/i',($c['component_key']??'').' '.($c['name']??''))?'target_temperature':'temperature';if(!empty($c['configured_role'])&&!in_array($c['configured_role'],['room_temperature','temperature','outside_temperature'],true)&&$field==='temperature')continue;}
            elseif($c['quantity']==='humidity')$field='humidity';elseif($c['quantity']==='heating_demand')$field='heating_demand';
            if($field===null)continue;[$lo,$hi]=match($field){'temperature'=>[-30,60],'target_temperature'=>[5,35],default=>[0,100]};$v=self::number($c['latest_value']??null,$lo,$hi);if($v!==null)$values[$field][]=$v;
        }
        foreach($values as $f=>$v)if(count($v)===1)$s[$f]=$v[0]; // Multiple independent sensors require a deliberate mapping, not a random winner.
        $t=$d['thermostat']??null;if(is_array($t)&&!empty($t['provider_enabled'])&&self::fresh($t['observed_at']??null,$now)){$s['target_temperature']=self::number($t['target_temperature']??null,5,35);$s['thermostat_output']=is_bool($t['thermostat_output']??null)?$t['thermostat_output']:null;$s['power']=$s['target_temperature']!==null?'ON':null;}
        foreach(['temperature'=>'temperature_source','humidity'=>'humidity_source','target_temperature'=>'target_source','heating_demand'=>'demand_source'] as $f=>$label)if($s[$f]!==null)$s[$label]=$d['local_provider'].' · device';
        return $s;
    }
    public static function record(\PDO $db,string $tenant,int $now): void {
        $q=$db->prepare('INSERT INTO device_climate_samples(tenant_id,device_key,observed_at,sample_json) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=observed_at');
        $at=$now;foreach(self::inventory($db,$tenant,$now) as $d)$q->execute([$tenant,$d['key'],$at,json_encode($d['sample'],JSON_THROW_ON_ERROR)]);
        // Bound storage, without removing existing provider/room history. Delete a bounded batch per cycle.
        $q=$db->prepare('DELETE FROM device_climate_samples WHERE tenant_id=? AND observed_at<? LIMIT 2000');$q->execute([$tenant,$now-31*86400]);
    }
    public static function history(\PDO $db,string $tenant,string $serial,?string $home,?string $account,int $start,int $end): array {
        $matches=array_values(array_filter(self::inventory($db,$tenant,$end),static fn($d)=>$d['serial']===$serial&&($home===null||$d['home_id']===$home)&&($account===null||$d['account_id']===$account)));
        if(count($matches)!==1)throw new AccountException(404,'Device not found or ambiguous identity');$d=$matches[0];
        $tol=Tolerances::resolve(Tolerances::read($db,$tenant),'device',$d['home_id']??'',$serial);
        $q=$db->prepare('SELECT observed_at,sample_json FROM device_climate_samples WHERE tenant_id=? AND device_key=? AND observed_at BETWEEN ? AND ? ORDER BY observed_at');$q->execute([$tenant,$d['key'],max(0,$start-180),$end]);$rows=[];
        while($r=$q->fetch(\PDO::FETCH_ASSOC))$rows[]=['at'=>(int)$r['observed_at'],'sample'=>json_decode($r['sample_json'],true,16,JSON_THROW_ON_ERROR)];
        return self::report($rows,$d['sample'],$start,$end,(float)$tol['lower'],(float)$tol['upper']);
    }
    public static function report(array $rows,array $current,int $start,int $end,float $lower,float $upper): array {
        $points=[];$comfort=[];$connectivity=[];$thermal=false;$inactive=0;
        foreach($rows as $row){$s=$row['sample'];$at=$row['at'];$t=$s['temperature'];$target=$s['target_temperature'];$online=$s['online'];$output=$s['thermostat_output'];$power=$s['power'];
            $active=$power==='ON'&&$target!==null&&$target>=10;$valid=$active&&$online===true&&$t!==null;
            $state=$valid?($t<$target-$lower-1e-9?'below':($t>$target+$upper+1e-9?'above':'in_range')):null;
            $calc=$valid?(int)round(max(0,min(100,($target-$t-$lower)*50))):($power==='OFF'&&$online===true?0:null);
            $thermal=$thermal||$t!==null||$target!==null||$s['humidity']!==null;
            $connect=$online===true?'online':($online===false?'offline':null);$connectivity[]=['at'=>$at,'value'=>$connect];$comfort[]=['at'=>$at,'value'=>$state];
            $points[]=['at'=>$at,'state'=>$state,'connection_state'=>$connect,'reason'=>$power==='OFF'||($power==='ON'&&$target!==null&&$target<10)?'inactive':($valid?'valid':'unknown'),'temperature'=>$valid?$t:null,'target'=>$valid?$target:null,'demand'=>$s['heating_demand'],'trend_temperature'=>$t,'trend_target'=>$target,'humidity'=>$s['humidity'],'trend_demand'=>$s['heating_demand'],'trend_power_demand'=>$calc,'thermostat_output'=>$output];
        }
        $current['calculated_estimate']=$current['online']===true&&$current['power']==='ON'&&$current['target_temperature']!==null&&$current['temperature']!==null&&$current['target_temperature']>=10?(int)round(max(0,min(100,($current['target_temperature']-$current['temperature']-$lower)*50))):($current['online']===true&&$current['power']==='OFF'?0:null);
        $thermal=$thermal||$current['temperature']!==null||$current['target_temperature']!==null||$current['humidity']!==null;
        for($i=0;$i+1<count($points);$i++)if($points[$i]['reason']==='inactive'&&$points[$i+1]['reason']==='inactive'&&$points[$i+1]['at']-$points[$i]['at']<=180)$inactive+=max(0,min($end,$points[$i+1]['at'])-max($start,$points[$i]['at']));
        $metrics=Monitoring::summarize($comfort,$start,$end);$metrics['inactive_seconds']=$inactive;$metrics['unclassified_seconds']=max(0,$metrics['unknown_seconds']-$inactive);
        $availability=Monitoring::summarize($connectivity,$start,$end);$regulation=Regulation::calculate($points,$start,$end,'zone',1800);
        $last=end($connectivity);$since=null;if($last&&$last['value']!==null&&$end-$last['at']<=180){$since=$last['at'];for($i=count($connectivity)-2;$i>=0;$i--){if($connectivity[$i]['value']!==$last['value']||$since-$connectivity[$i]['at']>180)break;$since=$connectivity[$i]['at'];}}
        return ['device_report'=>true,'thermal'=>$thermal,'current'=>$current,'metrics'=>$thermal?$metrics:$availability,'availability'=>$availability,'observed_since'=>$since,'last_state'=>$since===null?null:$last['value'],'regulation'=>$thermal?$regulation:Regulation::calculate(array_map(static fn($p)=>array_replace($p,['state'=>$p['connection_state']]),$points),$start,$end,'device',1800),'points'=>$thermal?$points:array_map(static fn($p)=>array_replace($p,['state'=>$p['connection_state']]),$points),'start'=>$start,'end'=>$end,'lower'=>$lower,'upper'=>$upper,'forecast_history'=>[],'temperature_forecast'=>null];
    }
}
