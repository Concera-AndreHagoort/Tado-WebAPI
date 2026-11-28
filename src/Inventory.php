<?php

declare(strict_types=1);

namespace Climate;

/** Read-only projection of tenant-scoped cached provider inventory. */
final class Inventory
{
    /**
     * Normalize cached homes and heating zones without cloud calls.
     *
     * @param array<string, mixed> $discovery Cached provider response.
     * @param int $cacheAt Unix timestamp of the last successful discovery.
     * @return array<string, mixed> Read-only inventory with source timestamps.
     */
    public static function project(array $discovery, int $cacheAt): array
    {
        $homes = [];
        foreach ($discovery['homes'] ?? [] as $home) {
            $zones = [];
            foreach ($home['zones'] ?? [] as $zone) {
                $state = $home['zone_states'][$zone['id']] ?? [];
                $sensor = $state['sensorDataPoints'] ?? [];
                $zones[] = [
                    'id' => 'tado_gen1:' . $home['id'] . ':' . $zone['id'],
                    'name' => $zone['name'],
                    'type' => $zone['type'] ?? null,
                    'temperature' => self::sensorValue($sensor['insideTemperature']['celsius'] ?? null),
                    'temperature_at' => $sensor['insideTemperature']['timestamp'] ?? null,
                    'humidity' => self::sensorValue($sensor['humidity']['percentage'] ?? null),
                    'humidity_at' => $sensor['humidity']['timestamp'] ?? null,
                    'target_temperature' => $state['setting']['temperature']['celsius'] ?? null,
                    'overlay_type' => $state['overlay']['termination']['type'] ?? null,
                    'overlay_duration_seconds' => $state['overlay']['termination']['durationInSeconds'] ?? null,
                    'power' => $state['setting']['power'] ?? null,
                    'heating_demand' => $state['activityDataPoints']['heatingPower']['percentage'] ?? null,
                    'connectivity' => $state['link']['state'] ?? null,
                    'capabilities' => ['temperature.read'],
                ];
            }
            $devices = [];
            foreach ($home['devices'] ?? [] as $device) {
                $devices[] = [
                    'serial' => $device['serialNo'] ?? null,
                    'type' => $device['deviceType'] ?? null,
                    'online' => $device['connectionState']['value'] ?? null,
                    'battery' => $device['batteryState'] ?? null,
                    'connection_at' => $device['connectionState']['timestamp'] ?? null,
                ];
            }
            $homes[] = ['id' => (string) $home['id'], 'name' => $home['name'], 'zones' => $zones, 'devices' => $devices];
        }
        return ['homes' => $homes, 'cache_at' => $cacheAt, 'read_only' => true];
    }
    /** Normalize numeric sensor values without turning missing data into zero. */
    private static function sensorValue(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    /** Flatten the same cached inventory used by the WebApp; never include simulator rows. */
    public static function entities(array $inventory, string $kind): array
    {
        if (!in_array($kind, ['zones', 'devices'], true)) throw new \InvalidArgumentException('Invalid entity type');
        $result = [];
        foreach ($inventory['homes'] ?? [] as $home) {
            foreach ($home[$kind] ?? [] as $entity) {
                if ($kind === 'devices') {
                    if (!is_string($entity['serial'] ?? null) || $entity['serial'] === '') continue;
                    $entity['id'] = 'tado_gen1:' . $home['id'] . ':' . $entity['serial'];
                    $entity['control_enabled'] = false;
                    $entity['capabilities'] = ['connectivity.read'];
                } else {
                    $entity['mode'] = match (true) {
                        $entity['power'] === 'OFF' => 'off',
                        $entity['power'] !== 'ON' => null,
                        $entity['overlay_type'] !== null => 'manual',
                        default => 'schedule',
                    };
                    if ($entity['control_enabled'] ?? false) {
                        $entity['capabilities'][] = 'temperature.write';
                        $entity['capabilities'][] = 'mode.write';
                    }
                }
                $result[] = $entity + ['provider' => 'tado_gen1', 'home_id' => $home['id'], 'home_name' => $home['name'], 'cache_at' => $inventory['cache_at']];
            }
        }
        return $result;
    }
}
