<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__."/PredictionSettings.php";

/** Conditional short-term estimate from local observations, not a heating controller. */
final class Forecast
{
    public const WINDOW = 7200;
    public const MAX_GAP = 2700;

    /** One bounded history query per home, regardless of the number of zones. */
    public static function forHome(\PDO $db, string $tenant, array $home, int $now): array
    {
        $settings = PredictionSettings::read($db,$tenant);
        if (($home['provider_enabled'] ?? true) === false) {
            $result=[];
            foreach ($home['zones'] ?? [] as $zone) {
                $result[$zone['id']]=self::estimate([], $zone, (int)($home['cache_at'] ?? 0), $now, $settings[$zone['id']]??PredictionSettings::DEFAULTS);
            }
            return $result;
        }
        $history = [];
        $ids = array_column($home['zones'] ?? [], 'id');
        if (!$ids) return [];
         $window=120; foreach ($ids as $id) $window=max($window,($settings[$id]??PredictionSettings::DEFAULTS)['window_minutes']);
        foreach (Performance::read($db, $tenant, $now-$window*60, $now, (string)$home['id']) as $row) {
            foreach ($row['inventory']['homes'] ?? [] as $building) {
                if ((string)$building['id'] !== (string)$home['id']) continue;
                $observed = array_column($building['zones'] ?? [], null, 'id');
                foreach ($ids as $id) $history[$id][$row['at']] = $observed[$id] ?? [];
            }
        }
        $result = [];
        foreach ($home['zones'] ?? [] as $zone) {
            $at = (int)($home['cache_at'] ?? 0);
            $samples = $history[$zone['id']] ?? [];
            // The authoritative cache may be newer than the monitoring history after a command.
            if ($at > 0 && $at <= $now) $samples[$at] = $zone;
            $result[$zone['id']] = self::estimate($samples, $zone, $at, $now, $settings[$zone['id']] ?? PredictionSettings::DEFAULTS);
        }
        return $result;
    }

    /** Repeated unchanged measurements are valid if the provider observation is fresh. */
    public static function estimate(array $samples, array $current, int $at, int $now, array $settings = PredictionSettings::DEFAULTS): array
    {
        $result = ['method'=>'recent_linear_trend', 'status'=>'unavailable', 'reason'=>null,
            'as_of'=>$now, 'observation_at'=>$at ?: null, 'baseline_temperature_c'=>null,
            'heating_demand_method'=>'proportional_temperature_deficit', 'heating_demand_band_c'=>$settings['demand_band'], 'settings'=>$settings,
            'sample_count'=>0, 'history_minutes'=>0, 'rate_c_per_hour'=>null, 'assumption'=>'recent temperature trend and operating conditions continue', 'hours'=>[]];
        for ($h=1;$h<=4;$h++) $result['hours'][]=['hours'=>$h,'at'=>$now+$h*3600,'temperature_c'=>null,'heating_demand'=>null];
        if (($current['provider_enabled'] ?? true) === false) { $result['reason']='provider_disabled'; return $result; }
        if (!$settings['enabled']) { $result['reason']='prediction_disabled'; return $result; }
        if (($current['temperature_source']??'')==='hap') { $result['reason']='hap_history_unavailable'; return $result; }
        $valid = static function(array $z, int $stamp): bool {
            $measured = strtotime($z['temperature_at'] ?? '');
            return ($z['connectivity'] ?? null)==='ONLINE' && empty($z['temperature_retained'])
                && is_numeric($z['temperature'] ?? null) && is_finite((float)$z['temperature'])
                && (float)$z['temperature'] >= -30 && (float)$z['temperature'] <= 60
                && $measured !== false && $measured <= $stamp
                && in_array($z['power'] ?? null,['ON','OFF'],true)
                && (($z['power'] ?? null)==='OFF' || is_numeric($z['target_temperature'] ?? null));
        };
        if ($at <= 0 || $at > $now || $now-$at > $settings['gap_minutes']*60 || !$valid($current,$at)) {
            $result['reason']='stale_or_unavailable_observation'; return $result;
        }
        // A fresh OFF setting implies zero conditional demand, even without a temperature trend.
        if ($current['power']==='OFF') {
            foreach ($result['hours'] as &$point) $point['heating_demand']=0;
            unset($point);
        }
        $result['baseline_temperature_c'] = (float)$current['temperature'];
        $samples[$at]=$current; krsort($samples,SORT_NUMERIC);
        $points=[]; $previous=$at;
        foreach ($samples as $stamp=>$zone) {
            $stamp=(int)$stamp;
            if ($stamp>$at) continue;
            if ($stamp<$now-$settings['window_minutes']*60 || $previous-$stamp>$settings['gap_minutes']*60 || !$valid($zone,$stamp)
                || $zone['power']!==$current['power'] || ($current['power']==='ON' && abs((float)$zone['target_temperature']-(float)$current['target_temperature'])>1e-6)) break;
            $points[]=[($stamp-$at)/3600,(float)$zone['temperature']]; $previous=$stamp;
        }
        $n=count($points); $span=$at-$previous;
        $result['sample_count']=$n; $result['history_minutes']=round($span/60,1);
        if ($n<$settings['minimum_samples'] || $span<$settings['minimum_minutes']*60) { $result['reason']='insufficient_consistent_history'; return $result; }
        // Least squares on the most recent uninterrupted operating regime.
        $sx=$sy=$sxx=$sxy=0.0;
        foreach ($points as [$x,$y]) { $sx+=$x; $sy+=$y; $sxx+=$x*$x; $sxy+=$x*$y; }
        $den=$n*$sxx-$sx*$sx;
        if ($den<=0) { $result['reason']='insufficient_consistent_history'; return $result; }
        $rate=($n*$sxy-$sx*$sy)/$den;
        $result['rate_c_per_hour']=round($rate,3);
        foreach ($result['hours'] as &$point) {
            $prediction=(float)$current['temperature']+$rate*($point['at']-$at)/3600;
            if ($prediction < -30 || $prediction > 60) { $result['reason']='extrapolation_out_of_range'; continue; }
            $point['temperature_c']=round($prediction,1);
            if ($current['power']==='ON' && is_finite((float)$current['target_temperature'])) {
                // Estimate the temperature deficit, not the provider controller output.
                $point['heating_demand']=(int)round(max(0,min(100,((float)$current['target_temperature']-$point['temperature_c'])*100/$settings['demand_band'])));
            }
        }
        unset($point);
        $result['status']=$result['reason']===null?'estimated':'partial';
        return $result;
    }
}
