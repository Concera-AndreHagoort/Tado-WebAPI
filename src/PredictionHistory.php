<?php

declare(strict_types=1);
namespace Climate;
require_once __DIR__.'/Forecast.php';
require_once __DIR__.'/Performance.php';
require_once __DIR__.'/Tolerances.php';
final class PredictionHistory
{
    public static function enrich(array $zone,array $forecast,array $settings,float $tolerance,int $at,int $now): array
    {
        $d=PredictionSettings::demand($zone,$forecast,$settings,$tolerance,$at,$now);
        foreach ($forecast['hours'] as &$p) {
            $p['power_demand']=null;
            if ($d['power_demand']!==null && ($zone['power']??null)==='OFF') $p['power_demand']=0;
            elseif ($d['power_demand']!==null && is_numeric($p['temperature_c']) && is_numeric($zone['target_temperature']??null)) $p['power_demand']=(int)round(max(0,min(100,((float)$zone['target_temperature']-$p['temperature_c']-$tolerance)*100/$settings['demand_band'])));
        }
        unset($p);
        return ['power_demand'=>$d['power_demand'],'power_demand_details'=>$d,'temperature_forecast'=>$forecast];
    }
    public static function record(\PDO $db,string $tenant,array $home,int $now): void
    {
        $settings=PredictionSettings::read($db,$tenant); $tol=Tolerances::read($db,$tenant);
        $forecasts=Forecast::forHome($db,$tenant,$home,$now);
        $sample=$db->prepare('INSERT INTO zone_demand_samples VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=observed_at');
        $history=$db->prepare('INSERT INTO zone_forecast_history (tenant_id,zone_id,bucket,calculated_at,forecast_json) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE bucket=bucket');
        foreach ($home['zones']??[] as $z) {
            if (($z['type']??'')!=='HEATING') continue;
            $id=$z['id']; $s=$settings[$id]??PredictionSettings::DEFAULTS; $f=$forecasts[$id]; $at=(int)($home['cache_at']??0);
            $r=self::enrich($z,$f,$s,Tolerances::resolve($tol,'zone',(string)$home['id'],$id)['lower'],$at,$now);
            $sample->execute([$tenant,$id,$at,$r['power_demand']]);
            if ($s['enabled']&&in_array($f['status'],['estimated','partial'],true)) $history->execute([$tenant,$id,intdiv($now,900),$now,json_encode($r['temperature_forecast'],JSON_THROW_ON_ERROR)]);
        }
    }
    public static function history(\PDO $db,string $tenant,string $id,int $start,int $end): array
    {
        $q=$db->prepare('SELECT observed_at,power_demand FROM zone_demand_samples WHERE tenant_id=? AND zone_id=? AND observed_at BETWEEN ? AND ?'); $q->execute([$tenant,$id,$start,$end]); $d=[];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) $d[(int)$r['observed_at']]=$r['power_demand']===null?null:(int)$r['power_demand'];
        $q=$db->prepare('SELECT calculated_at,forecast_json FROM zone_forecast_history WHERE tenant_id=? AND zone_id=? AND calculated_at BETWEEN ? AND ? ORDER BY calculated_at'); $q->execute([$tenant,$id,max(0,$start-14400),$end]); $h=[];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) foreach (json_decode($r['forecast_json'],true,32,JSON_THROW_ON_ERROR)['hours'] as $p) if ($p['at']>=$start&&$p['at']<=$end) $h[]=$p+['calculated_at'=>(int)$r['calculated_at']];
        return [$d,$h];
    }
}
