<?php

declare(strict_types=1);

namespace Climate;

/** Stores successful provider observations and calculates time-weighted metrics. */
final class Monitoring
{
    /** Persist a fresh inventory observation, deduplicated by provider cache time. */
    public static function record(\PDO $db, string $tenant, array $inventory): void
    {
        $query = $db->prepare('INSERT INTO monitoring_samples (tenant_id, observed_at, inventory_json) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE observed_at=observed_at');
        $query->execute([$tenant, $inventory['cache_at'], json_encode($inventory, JSON_THROW_ON_ERROR)]);
    }

    /** Record only a freshly observed home; duplicate observations in the same second are ignored. */
    public static function recordHome(\PDO $db, string $tenant, string $home, array $inventory): void
    {
        $q=$db->prepare('INSERT INTO monitoring_home_samples (tenant_id,home_id,observed_at,inventory_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=observed_at');
        $q->execute([$tenant,$home,$inventory['cache_at'],json_encode($inventory,JSON_THROW_ON_ERROR)]);
    }

    /**
     * Calculate observed availability or temperature tracking over a bounded window.
     * Intervals are credited only between consecutive valid observations within the gap limit.
     *
     * @param array<int,array{at:int,value:?string}> $samples Ordered observations.
     * @return array<string,mixed> Durations and coverage; unknown time is never downtime.
     */
    public static function summarize(array $samples, int $start, int $end, int $gap = 180): array
    {
        $seconds = ['online'=>0, 'offline'=>0, 'in_range'=>0, 'below'=>0, 'above'=>0];
        for ($i = 0; $i + 1 < count($samples); $i++) {
            $a = $samples[$i];
            $b = $samples[$i + 1];
            $duration = $b['at'] - $a['at'];
            if ($duration <= 0 || $duration > $gap || !isset($seconds[$a['value'] ?? '']) || !isset($seconds[$b['value'] ?? ''])) {
                continue;
            }
            $seconds[$a['value']] += max(0, min($end, $b['at']) - max($start, $a['at']));
        }
        $valid = array_sum($seconds);
        $device = $seconds['online'] + $seconds['offline'];
        $temperature = $seconds['in_range'] + $seconds['below'] + $seconds['above'];
        return $seconds + [
            'unknown_seconds' => max(0, $end - $start - $valid),
            'coverage_percentage' => $end > $start ? 100 * $valid / ($end - $start) : null,
            'availability_percentage' => $device ? 100 * $seconds['online'] / $device : null,
            'tir_percentage' => $temperature ? 100 * $seconds['in_range'] / $temperature : null,
        ];
    }

    /** Classify an observed active zone against asymmetric Celsius tolerances. */
    public static function classify(array $zone, int $at, float $lower, float $upper, float $comfortMinimum = 10.0): ?string
    {
        $measured = strtotime($zone['temperature_at'] ?? '');
        if (($zone['power'] ?? null) !== 'ON' || ($zone['connectivity'] ?? null) !== 'ONLINE'
            || !empty($zone['temperature_retained'])
            || !is_numeric($zone['temperature'] ?? null) || !is_numeric($zone['target_temperature'] ?? null)
            || (float) $zone['target_temperature'] < $comfortMinimum
            || $measured === false || $measured > $at) {
            return null;
        }
        $error = (float) $zone['temperature'] - (float) $zone['target_temperature'];
        return $error < -$lower - 1e-9 ? 'below' : ($error > $upper + 1e-9 ? 'above' : 'in_range');
    }
}
