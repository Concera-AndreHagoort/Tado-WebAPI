<?php

declare(strict_types=1);
namespace Climate;

/** Provider-independent channels and room source selection. Never executes controls. */
final class Measurements
{
    public const QUANTITIES = [
        'temperature'=>['unit'=>'°C','min'=>-100,'max'=>200],
        'dew_point'=>['unit'=>'°C','min'=>-100,'max'=>100],
        'precipitation_rate'=>['unit'=>'mm/h','min'=>0,'max'=>10000],
        'humidity'=>['unit'=>'%','min'=>0,'max'=>100],
        'voltage'=>['unit'=>'V','min'=>0,'max'=>100000],
        'current'=>['unit'=>'A','min'=>0,'max'=>100000],
        'power'=>['unit'=>'W','min'=>-100000000,'max'=>100000000],
        'energy'=>['unit'=>'kWh','min'=>0,'max'=>1000000000000],
        'gas_volume'=>['unit'=>'m³','min'=>0,'max'=>1000000000000],
        'flow'=>['unit'=>'L/min','min'=>0,'max'=>100000],
        'illuminance'=>['unit'=>'lx','min'=>0,'max'=>1000000],
        'solar_irradiance'=>['unit'=>'W/m²','min'=>0,'max'=>2000],
        'pressure'=>['unit'=>'hPa','min'=>0,'max'=>2000],
        'wind_speed'=>['unit'=>'km/h','min'=>0,'max'=>500],
        'precipitation'=>['unit'=>'mm','min'=>0,'max'=>100000],
        'percentage'=>['unit'=>'%','min'=>0,'max'=>100],
        'status'=>['unit'=>'','min'=>-1000000000,'max'=>1000000000],
        'custom'=>['unit'=>'','min'=>-1e15,'max'=>1e15],
        'co2'=>['unit'=>'ppm','min'=>0,'max'=>100000],
    ];
    public const ROLES = [
        'room_temperature'=>'temperature','room_humidity'=>'humidity','floor_temperature'=>'temperature',
        'water_supply_temperature'=>'temperature','water_return_temperature'=>'temperature',
        'dew_point'=>'dew_point','precipitation_rate'=>'precipitation_rate','solar_irradiance'=>'solar_irradiance','outside_temperature'=>'temperature','outside_humidity'=>'humidity','wind_speed'=>'wind_speed','air_pressure'=>'pressure','precipitation'=>'precipitation','cloud_cover'=>'percentage','electrical_power'=>'power','electrical_energy'=>'energy',
        'gas_volume'=>'gas_volume','water_flow'=>'flow','light_intensity'=>'illuminance','air_co2'=>'co2',
    ];
    private static function key(mixed $value,int $max): string
    {
        if(!is_string($value)||strlen($value)>$max||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]*$/D',$value))throw new \InvalidArgumentException('Invalid channel identifier');
        return $value;
    }
    private static function integer(mixed $v,int $min,int $max): int
    {
        if(!is_int($v)||$v<$min||$v>$max)throw new \InvalidArgumentException('Integer outside permitted range');
        return $v;
    }
    public static function registration(array $body): array
    {
        $provider=strtolower(self::key($body['provider']??null,40));
        if(in_array($provider,['tado','tado_gen1','hap','tado_gen2'],true))throw new \InvalidArgumentException('Reserved native provider');
        $name=$body['name']??null;
        if(!is_string($name)||trim($name)===''||strlen($name)>150)throw new \InvalidArgumentException('Invalid channel name');
        $quantity=$body['quantity']??null;
        if(!is_string($quantity)||!isset(self::QUANTITIES[$quantity]))throw new \InvalidArgumentException('Unsupported quantity');
        return ['provider'=>$provider,'device_key'=>self::key($body['device_key']??null,128),'component_key'=>self::key($body['component_key']??null,80),'name'=>trim($name),'quantity'=>$quantity,'max_age_seconds'=>self::integer($body['max_age_seconds']??300,30,86400)];
    }
    public static function assignment(array $body,string $quantity,array $zones): array
    {
        $zone=$body['zone_id']??null; $role=$body['measurement_role']??null;
        if($zone===null && $role===null)return [null,null,self::integer($body['priority']??200,1,1000),self::integer($body['max_age_seconds']??300,30,86400)];
        if(!is_string($zone)||!in_array($zone,$zones,true))throw new \InvalidArgumentException('Unknown room');
        if(!is_string($role)||(self::ROLES[$role]??null)!==$quantity)throw new \InvalidArgumentException('Measurement role incompatible with quantity');
        return [$zone,$role,self::integer($body['priority']??200,1,1000),self::integer($body['max_age_seconds']??300,30,86400)];
    }
    public static function sample(array $body,string $quantity,int $now): array
    {
        $value=$body['value']??null; $at=$body['observed_at']??null; $q=self::QUANTITIES[$quantity]??null;
        if(!$q||(!is_int($value)&&!is_float($value))||!is_finite((float)$value)||$value<$q['min']||$value>$q['max'])throw new \InvalidArgumentException('Invalid measurement value');
        // Reject future timestamps so a bad sensor cannot pin the latest reading.
        return [(float)$value,self::integer($at,1,$now)];
    }
    public static function channels(\PDO $db,string $tenant): array
    {
        $q=$db->prepare('SELECT * FROM measurement_channels WHERE tenant_id=? ORDER BY provider,device_key,component_key');$q->execute([$tenant]);
        return array_map([self::class,'publicChannel'],$q->fetchAll(\PDO::FETCH_ASSOC));
    }
    public static function publicChannel(array $row): array
    {
        unset($row['tenant_id']);$row['id']=(string)$row['id'];
        foreach(['priority','max_age_seconds','observed_at','received_at'] as $k)$row[$k]=isset($row[$k])?(int)$row[$k]:null;
        $row['latest_value']=isset($row['latest_value'])?(float)$row['latest_value']:null;
        $row['unit']=self::QUANTITIES[$row['quantity']]['unit'];return $row;
    }
    public static function channel(\PDO $db,string $tenant,string $id,bool $lock=false): array
    {
        $q=$db->prepare('SELECT * FROM measurement_channels WHERE tenant_id=? AND id=?'.($lock?' FOR UPDATE':''));$q->execute([$tenant,$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);
        if(!$row)throw new AccountException(404,'Measurement channel not found');return self::publicChannel($row);
    }
    public static function create(\PDO $db,string $tenant,array $body): array
    {
        $r=self::registration($body);
        try{$db->prepare('INSERT INTO measurement_channels(tenant_id,provider,device_key,component_key,name,quantity,max_age_seconds) VALUES(?,?,?,?,?,?,?)')->execute([$tenant,...array_values($r)]);}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1062)throw new AccountException(409,'Channel already registered');throw $e;}
        return self::channel($db,$tenant,$db->lastInsertId());
    }
    public static function assign(\PDO $db,string $tenant,string $id,array $body,array $zones): array
    {
        $channel=self::channel($db,$tenant,$id);$values=self::assignment($body+['max_age_seconds'=>$channel['max_age_seconds'],'priority'=>$channel['priority']],$channel['quantity'],$zones);
        $db->prepare('UPDATE measurement_channels SET zone_id=?,measurement_role=?,priority=?,max_age_seconds=? WHERE tenant_id=? AND id=?')->execute([...$values,$tenant,$id]);
        return self::channel($db,$tenant,$id);
    }
    public static function ingest(\PDO $db,string $tenant,string $id,array $body,int $now): array
    {
        $ownTransaction=!$db->inTransaction();if($ownTransaction)$db->beginTransaction();
        try{
            $channel=self::channel($db,$tenant,$id,true);[$value,$at]=self::sample($body,$channel['quantity'],$now);
            $q=$db->prepare('SELECT `value` FROM measurement_samples WHERE channel_id=? AND observed_at=?');$q->execute([$id,$at]);$old=$q->fetchColumn();
            if($old!==false && (float)$old!==$value)throw new AccountException(409,'Conflicting measurement at existing timestamp');
            if($old===false){
                $db->prepare('INSERT INTO measurement_samples(channel_id,observed_at,`value`,received_at) VALUES(?,?,?,?)')->execute([$id,$at,$value,$now]);
            }
            // Identical historical samples may restore a deliberately invalidated latest reading.
            if($channel['observed_at']===null||$at>$channel['observed_at'])$db->prepare('UPDATE measurement_channels SET latest_value=?,observed_at=?,received_at=? WHERE tenant_id=? AND id=?')->execute([$value,$at,$now,$tenant,$id]);
            $result=self::channel($db,$tenant,$id);if($ownTransaction)$db->commit();return $result;
        }catch(\Throwable $e){if($ownTransaction&&$db->inTransaction())$db->rollBack();throw $e;}
    }
    public static function history(\PDO $db,string $tenant,string $id,int $since): array
    {
        self::channel($db,$tenant,$id);$q=$db->prepare('SELECT observed_at,`value`,received_at FROM measurement_samples WHERE channel_id=? AND observed_at>=? ORDER BY observed_at DESC LIMIT 2000');$q->execute([$id,$since]);
        return array_reverse(array_map(static fn($r)=>['observed_at'=>(int)$r['observed_at'],'value'=>(float)$r['value'],'received_at'=>(int)$r['received_at']],$q->fetchAll(\PDO::FETCH_ASSOC)));
    }
    /** Select a fresh source, never average or pretend a stale sample is current. */
    public static function resolve(array $sources,int $now): array
    {
        usort($sources,static fn($a,$b)=>[$a['priority'],!str_starts_with($a['source_id'],'native:'),(string)$a['source_id']]<=>[$b['priority'],!str_starts_with($b['source_id'],'native:'),(string)$b['source_id']]);
        $selected=null;
        foreach($sources as &$s){
            $s['status']=!isset($s['value'],$s['observed_at'])?'unavailable':(($s['eligible']??true)&&$s['observed_at']<=$now&&$now-$s['observed_at']<=$s['max_age_seconds']?'fresh':'stale');
            if($selected===null&&$s['status']==='fresh')$selected=$s;
        }unset($s);
        return ['value'=>$selected['value']??null,'unit'=>$sources[0]['unit']??null,'status'=>$selected?'available':'unavailable','selected_source'=>$selected['source_id']??null,'observed_at'=>$selected['observed_at']??null,'sources'=>$sources];
    }
    public static function zone(array $zone,array $channels,int $now): array
    {
        $roles=[];
        foreach($channels as $c){
            if(($c['zone_id']??null)!==$zone['id']||!isset(self::ROLES[$c['measurement_role']??'']))continue;
            $roles[$c['measurement_role']][]=['source_id'=>'channel:'.$c['id'],'provider'=>$c['provider'],'device_key'=>$c['device_key'],'component_key'=>$c['component_key'],'name'=>$c['name'],'priority'=>$c['priority'],'value'=>$c['latest_value'],'unit'=>$c['unit'],'observed_at'=>$c['observed_at'],'max_age_seconds'=>$c['max_age_seconds'],'timestamp_kind'=>'provider_observation','received_at'=>$c['received_at']??null];
        }
        foreach(['temperature'=>'room_temperature','humidity'=>'room_humidity'] as $field=>$role){
            $at=strtotime((string)($zone[$field.'_at']??''));$v=$zone[$field]??null;
            $source=($zone[$field.'_source']??'')==='hap'?'tado_hap':'tado_gen1';
            $roles[$role][]=['source_id'=>'native:'.$zone['id'].':'.$field,'provider'=>$source,'name'=>'Native room '.$field,'priority'=>100,'value'=>is_numeric($v)&&is_finite((float)$v)?(float)$v:null,'unit'=>self::QUANTITIES[$field]['unit'],'observed_at'=>$at===false?null:$at,'max_age_seconds'=>$source==='tado_hap'?300:900,'timestamp_kind'=>$zone[$field.'_timestamp_kind']??'provider_observation','eligible'=>!($zone[$field.'_retained']??false)&&($source==='tado_hap'||(($zone['provider_enabled']??true)&&!($zone['data_stale']??false)&&($zone['connectivity']??null)==='ONLINE'))];
        }
        $out=[];foreach($roles as $role=>$sources)$out[$role]=self::resolve($sources,$now);return $out;
    }
}
