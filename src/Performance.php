<?php

declare(strict_types=1);

namespace Climate;

require_once __DIR__ . "/Regulation.php";

/** Tenant-scoped historical reporting over existing inventory snapshots. */
final class Performance
{
    /**
     * Read a bounded reporting window, including one preceding observation.
     *
     * @param \PDO $db Database connection.
     * @param string $tenant Authenticated tenant identifier.
     * @param int $start Window start in UTC epoch seconds.
     * @param int $end Window end in UTC epoch seconds.
     * @return \Generator Historical snapshots in chronological order.
     */
    public static function read(\PDO $db, string $tenant, int $start, int $end, string $home): \Generator
    {
        $db->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $query = $db->prepare('SELECT observed_at, inventory_json FROM monitoring_samples m WHERE tenant_id=? AND observed_at BETWEEN ? AND ? AND NOT EXISTS (SELECT 1 FROM monitoring_home_samples h WHERE h.tenant_id=m.tenant_id AND h.home_id=? AND h.observed_at=m.observed_at) UNION ALL SELECT observed_at,inventory_json FROM monitoring_home_samples WHERE tenant_id=? AND home_id=? AND observed_at BETWEEN ? AND ? ORDER BY observed_at');
        $query->execute([$tenant,max(0,$start-180),$end,$home,$tenant,$home,max(0,$start-180),$end]);
        try {
            while ($row = $query->fetch(\PDO::FETCH_ASSOC)) {
                yield ['at' => (int) $row['observed_at'], 'inventory' => json_decode($row['inventory_json'], true, 512, JSON_THROW_ON_ERROR)];
            }
        } finally { $query->closeCursor(); $db->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true); }
    }

    /**
     * Calculate time-weighted metrics for one entity, retaining missing observations.
     *
     * @param iterable $rows Ordered inventory snapshots.
     * @param string $home Home identifier.
     * @param string $id Zone ID or device serial.
     * @param string $kind Either zone or device.
     * @param int $start Window start.
     * @param int $end Window end.
     * @param float $lower Lower temperature tolerance.
     * @param float $upper Upper temperature tolerance.
     * @return array Metrics and chart observations.
     */
    public static function report(iterable $rows, string $home, string $id, string $kind, int $start, int $end, float $lower, float $upper, int $settling = 1800, float $comfortMinimum = 10.0): array
    {
        $samples = [];
        $points = [];
        foreach ($rows as $row) {
            $at = $row['at'];
            $entity = null;
            foreach ($row['inventory']['homes'] ?? [] as $building) {
                if ((string) $building['id'] !== $home) {
                    continue;
                }
                foreach ($building[$kind === 'zone' ? 'zones' : 'devices'] ?? [] as $candidate) {
                    if (($candidate[$kind === 'zone' ? 'id' : 'serial'] ?? null) === $id) {
                        $entity = $candidate;
                        break;
                    }
                }
            }
            $value = null;
            if ($entity !== null) {
                $value = $kind === 'zone' ? Monitoring::classify($entity, $at, $lower, $upper, $comfortMinimum)
                    : match ($entity['online'] ?? null) { true => 'online', false => 'offline', default => null };
            }
            $samples[] = ['at' => $at, 'value' => $value];
            $reason = $kind === 'zone' && $entity !== null && (($entity['power'] ?? null) === 'OFF' || (($entity['power'] ?? null) === 'ON' && is_numeric($entity['target_temperature'] ?? null) && (float) $entity['target_temperature'] < $comfortMinimum)) ? 'inactive' : ($value === null ? 'unknown' : 'valid');
            // Trend observations are independent of comfort KPI eligibility.
            $observed = static function (string $field, string $timestamp) use ($entity, $at): ?float {
                if (($entity['connectivity'] ?? null) !== 'ONLINE' || !empty($entity[$field . '_retained']) || !is_numeric($entity[$field] ?? null)) return null;
                $measured = strtotime($entity[$timestamp] ?? '');
                return $measured !== false && $measured <= $at ? (float) $entity[$field] : null;
            };
            $trendTemperature = $kind === 'zone' ? $observed('temperature', 'temperature_at') : null;
            $humidity = $kind === 'zone' ? $observed('humidity', 'humidity_at') : null;
            if ($humidity !== null && ($humidity < 0 || $humidity > 100)) $humidity = null;
            $trendTarget = $kind === 'zone' && ($entity['connectivity'] ?? null) === 'ONLINE' && ($entity['power'] ?? null) === 'ON' && is_numeric($entity['target_temperature'] ?? null) ? (float) $entity['target_temperature'] : null;
            $demand = $entity['heating_demand'] ?? null;
            $trendDemand = $kind === 'zone' && ($entity['connectivity'] ?? null) === 'ONLINE' && is_numeric($demand) && is_finite((float) $demand) && $demand >= 0 && $demand <= 100 ? (float) $demand : null;
            $points[] = ['trend_demand' => $trendDemand, 'trend_temperature' => $trendTemperature, 'trend_target' => $trendTarget, 'humidity' => $humidity, 'reason' => $reason, 'at' => $at, 'state' => $value, 'temperature' => $value !== null && $kind === 'zone' ? $entity['temperature'] : null, 'demand' => $kind === 'zone' ? ($entity['heating_demand'] ?? null) : null, 'target' => $value !== null && $kind === 'zone' ? $entity['target_temperature'] : null];
        }
        $metrics = Monitoring::summarize($samples, $start, $end);
        $inactive = 0;
        for ($i = 0; $i + 1 < count($points); $i++) {
            $a = $points[$i];
            $b = $points[$i + 1];
            if ($a['reason'] === 'inactive' && $b['reason'] === 'inactive' && $b['at'] > $a['at'] && $b['at'] - $a['at'] <= 180) {
                $inactive += max(0, min($end, $b['at']) - max($start, $a['at']));
            }
        }
        $metrics['inactive_seconds'] = $inactive;
        $metrics['unclassified_seconds'] = $metrics['unknown_seconds'] - $inactive;
        $metrics['comfort_minimum_c'] = $comfortMinimum;
        $since = null;
        $last = end($samples);
        if ($last && $last['value'] !== null && $end - $last['at'] <= 180) {
            $since = $last['at'];
            for ($i = count($samples) - 2; $i >= 0; $i--) {
                if ($samples[$i]['value'] !== $last['value'] || $since - $samples[$i]['at'] > 180) {
                    break;
                }
                $since = $samples[$i]['at'];
            }
        }
        return ['metrics' => $metrics, 'observed_since' => $since, 'last_state' => $since === null ? null : $last['value'], 'regulation' => Regulation::calculate($points, $start, $end, $kind, $settling), 'points' => $points, 'start' => $start, 'end' => $end, 'lower' => $lower, 'upper' => $upper];
    }
}
