<?php

declare(strict_types=1);
namespace Climate;

final class PredictionSettings
{
    public const DEFAULTS=['enabled'=>true,'demand_enabled'=>true,'minimum_minutes'=>30,'minimum_samples'=>3,'window_minutes'=>120,'gap_minutes'=>45,'demand_band'=>2.0,'use_prediction'=>true,'prediction_influence'=>50,'prediction_horizon'=>1];
    public static function validate(array $body): array
    {
        $s=self::DEFAULTS;
        foreach (['enabled','demand_enabled','use_prediction'] as $k) {
            if (array_key_exists($k,$body)) { if (!is_bool($body[$k])) throw new \InvalidArgumentException('Invalid '.$k); $s[$k]=$body[$k]; }
        }
        foreach (['minimum_minutes'=>[5,360],'minimum_samples'=>[3,100],'window_minutes'=>[15,360],'gap_minutes'=>[1,120],'prediction_influence'=>[0,100],'prediction_horizon'=>[1,4]] as $k=>[$lo,$hi]) {
            if (array_key_exists($k,$body)) { if (!is_int($body[$k]) || $body[$k]<$lo || $body[$k]>$hi) throw new \InvalidArgumentException('Invalid '.$k); $s[$k]=$body[$k]; }
        }
        if (array_key_exists('demand_band',$body)) { $v=$body['demand_band']; if ((!is_int($v)&&!is_float($v))||!is_finite((float)$v)||$v<0.1||$v>10) throw new \InvalidArgumentException('Invalid demand_band'); $s['demand_band']=(float)$v; }
        if ($s['minimum_minutes']>$s['window_minutes']) throw new \InvalidArgumentException('Minimum history exceeds window');
        return $s;
    }
    public static function read(\PDO $db,string $tenant): array
    {
        $q=$db->prepare('SELECT zone_id,settings_json FROM zone_prediction_settings WHERE tenant_id=?'); $q->execute([$tenant]); $out=[];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) $out[$r['zone_id']]=self::validate(json_decode($r['settings_json'],true,32,JSON_THROW_ON_ERROR));
        return $out;
    }
    public static function save(\PDO $db,string $tenant,string $id,array $body): array
    {
        $s=self::validate($body);
        $q=$db->prepare('INSERT INTO zone_prediction_settings (tenant_id,zone_id,settings_json) VALUES (?,?,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json)');
        $q->execute([$tenant,$id,json_encode($s,JSON_THROW_ON_ERROR)]); return $s;
    }
    public static function demand(array $zone,array $forecast,array $s,float $tolerance,int $at,int $now): array
    {
        $details=['method'=>'temperature_deficit_with_prediction','tolerance'=>$tolerance,'demand_band'=>$s['demand_band'],'current_demand'=>null,'predicted_demand'=>null,'prediction_influence'=>$s['prediction_influence']/100,'prediction_horizon_hours'=>$s['prediction_horizon'],'prediction_used'=>false,'power_demand'=>null];
        $stamp=strtotime($zone['temperature_at']??'');
        if (($zone['temperature_source']??'')==='hap') $at=(int)($zone['hap']['observed_at']??0);
        $details['temperature_source']=$zone['temperature_source']??'cloud';
        if (!$s['demand_enabled']||($zone['provider_enabled']??true)===false||($zone['connectivity']??'')!=='ONLINE'||$at<=0||$at>$now||$now-$at>$s['gap_minutes']*60) return $details;
        if (($zone['power']??null)==='OFF') { $details['current_demand']=$details['power_demand']=0; return $details; }
        if (($zone['power']??null)!=='ON'||!empty($zone['temperature_retained'])||$stamp===false||$stamp>$now||$now-$stamp>$s['gap_minutes']*60||!is_numeric($zone['temperature']??null)||!is_numeric($zone['target_temperature']??null)) return $details;
        $t=(float)$zone['temperature']; $target=(float)$zone['target_temperature'];
        if (!is_finite($t)||!is_finite($target)||$t< -30||$t>60) return $details;
        $base=static fn(float $v):float=>max(0,min(100,($target-$v-$tolerance)*100/$s['demand_band']));
        $current=$base($t); $value=$current; $details['current_demand']=(int)round($current);
        $p=$forecast['hours'][$s['prediction_horizon']-1]['temperature_c']??null;
        if ($s['use_prediction']&&$s['prediction_influence']>0&&($forecast['status']??'')==='estimated'&&is_numeric($p)) {
            $future=$base((float)$p); $details['predicted_demand']=(int)round($future); $details['prediction_used']=true;
            $value=max($current,$current+($future-$current)*$s['prediction_influence']/100);
        }
        $details['power_demand']=(int)round($value+1e-9); return $details;
    }
}
