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
            $deviceZones = [];
            foreach ($home['zones'] ?? [] as $zone) {
                // Provider-reported membership only; never infer from device type or name.
                foreach ($zone['devices'] ?? [] as $member) {
                    $serial = $member['serialNo'] ?? null;
                    if (!is_string($serial) || $serial === '') continue;
                    $id = 'tado_gen1:' . $home['id'] . ':' . $zone['id'];
                    $deviceZones[$serial][$id] = ['id' => $id, 'name' => $zone['name']];
                }
                $state = $home['zone_states'][$zone['id']] ?? [];
                $sensor = $state['sensorDataPoints'] ?? [];
                $demand = $state['activityDataPoints']['heatingPower']['percentage'] ?? null;
                $level = self::demandLevel($demand);
                $demand = $level === null ? null : $demand + 0;
                $zones[] = [
                    'id' => 'tado_gen1:' . $home['id'] . ':' . $zone['id'],
                    'name' => $zone['name'],
                    'home_id' => (string) $home['id'],
                    'home_name' => $home['name'],
                    'type' => $zone['type'] ?? null,
                    'temperature' => self::sensorValue($sensor['insideTemperature']['celsius'] ?? null),
                    'temperature_retained' => !empty($state['_retained_sensors']['insideTemperature']),
                    'temperature_at' => $sensor['insideTemperature']['timestamp'] ?? null,
                    'humidity' => self::sensorValue($sensor['humidity']['percentage'] ?? null),
                    'humidity_retained' => !empty($state['_retained_sensors']['humidity']),
                    'humidity_at' => $sensor['humidity']['timestamp'] ?? null,
                    'target_temperature' => $state['setting']['temperature']['celsius'] ?? null,
                    'overlay_type' => $state['overlay']['termination']['type'] ?? null,
                    'overlay_duration_seconds' => $state['overlay']['termination']['durationInSeconds'] ?? null,
                    'power' => $state['setting']['power'] ?? null,
                    'heating_demand' => $demand,
                    'heating_demand_level' => $level,
                    'heating_demand_label' => match ($level) { 0 => 'NONE', 1 => 'LOW', 2 => 'MEDIUM', 3 => 'HIGH', default => null },
                    'heating_demand_at' => $state['activityDataPoints']['heatingPower']['timestamp'] ?? null,
                    'heating_demand_observed_at' => $demand !== null ? ($state['_heating_demand_observed_at'] ?? null) : null,
                    'connectivity' => $state['link']['state'] ?? null,
                    'capabilities' => ['temperature.read'],
                ];
            }
            $devices = [];
            foreach ($home['devices'] ?? [] as $device) {
                $serial = $device['serialNo'] ?? null;
                $memberships = is_string($serial) ? array_values($deviceZones[$serial] ?? []) : [];
                $devices[] = [
                    'serial' => $serial,
                    'home_id' => (string) $home['id'],
                    'home_name' => $home['name'],
                    'zones' => $memberships,
                    'room_name' => count($memberships) === 1 ? $memberships[0]['name'] : null,
                    'type' => $device['deviceType'] ?? null,
                    'online' => $device['connectionState']['value'] ?? null,
                    'battery_powered' => self::batteryPowered($device['deviceType'] ?? null, $device['batteryState'] ?? null),
                    'battery' => self::batteryPowered($device['deviceType'] ?? null, $device['batteryState'] ?? null) ? ($device['batteryState'] ?? null) : null,
                    'connection_at' => $device['connectionState']['timestamp'] ?? null,
                ];
                if(is_string($device['name']??null)&&trim($device['name'])!=='')$devices[array_key_last($devices)]['name']=$device['name'];
            }
            if (array_key_exists('provider_enabled',$home)) {
                foreach ($zones as &$zone) { $zone['provider_enabled']=$home['provider_enabled']; if (!$home['provider_enabled']) { $zone['data_stale']=true; $zone['control_enabled']=false; } }
                unset($zone);
                foreach ($devices as &$device) { $device['provider_enabled']=$home['provider_enabled']; if (!$home['provider_enabled']) $device['data_stale']=true; }
                unset($device);
            }
            $homes[] = ['id' => (string) $home['id'], 'name' => $home['name'], 'zones' => $zones, 'devices' => $devices] + array_intersect_key($home,array_flip(['account_id','cache_at','provider_enabled']));
            if (($home['provider_enabled'] ?? true) === false) $homes[array_key_last($homes)]['data_stale']=true;
        }
        return ['homes' => $homes, 'cache_at' => $cacheAt, 'read_only' => true];
    }
    /** Reject inventory loss before committing a new cache or advancing its timestamp. */
    public static function assertNonDestructiveDiscovery(array $homes,array $previous): void
    {
        if (!$homes) throw new \DomainException('Tado returned no homes; previous inventory retained');
        $new=[];$usable=false;
        foreach($homes as $h){
            $id=(string)($h['id']??'');
            if($id===''||isset($new[$id]))throw new \DomainException('Tado returned invalid or duplicate home identifiers; previous inventory retained');
            $new[$id]=$h;$usable=$usable||!empty($h['zones'])||!empty($h['devices']);
        }
        if(!$usable)throw new \DomainException('Tado returned no zones or devices; previous inventory retained');
        $old=[];foreach($previous as $h){
            $id=(string)$h['id'];$old[$id]=$h;
            if((!empty($h['zones'])||!empty($h['devices']))&&!isset($new[$id]))throw new \DomainException('Tado omitted a previously populated home; previous inventory retained');
        }
        foreach($homes as $h){$p=$old[(string)$h['id']]??[];
            foreach(['zones','devices'] as $kind)if(!empty($p[$kind])&&empty($h[$kind]))throw new \DomainException('Tado returned empty '.$kind.' for a previously populated home; previous inventory retained');
        }
    }
    /** Known mains devices never show a battery, even if a provider supplies a placeholder. */
    public static function batteryPowered(mixed $type, mixed $state): bool
    {
        if (is_string($type) && preg_match('/^(IB|BR|WR)/D', $type)) return false;
        if (in_array($type, ['SU02','SU02B','RU02','VA02','ST01','SRT01'], true)) return true;
        return is_string($state) && in_array(strtoupper($state), ['NORMAL','LOW','CRITICAL','VERY_LOW','OK','FULL'], true);
    }

    /** Carry forward only omitted sensor readings from the same home and zone. */
    public static function retainSensors(array $state, array $previous): array
    {
        unset($state['_retained_sensors']);
        foreach (['insideTemperature'=>'celsius', 'humidity'=>'percentage'] as $sensor=>$field) {
            if (self::sensorValue($state['sensorDataPoints'][$sensor][$field] ?? null) !== null) continue;
            $old = $previous['sensorDataPoints'][$sensor] ?? [];
            if (self::sensorValue($old[$field] ?? null) === null) continue;
            $state['sensorDataPoints'][$sensor] = $old;
            $state['_retained_sensors'][$sensor] = true;
        }
        return $state;
    }

    /** Observation time is distinct from the provider's value timestamp. */
    public static function observeDemand(array $state,int $now): array
    {
        unset($state['_heating_demand_observed_at']);
        if(self::demandLevel($state['activityDataPoints']['heatingPower']['percentage']??null)!==null)
            $state['_heating_demand_observed_at']=$now;
        return $state;
    }

    /** Freshly read numeric demand may be unchanged; legacy caches use the provider timestamp. */
    public static function demandObservation(array $zone,int $now,int $age): ?int
    {
        if(($zone['provider_enabled']??true)===false||!empty($zone['data_stale'])||!empty($zone['heating_demand_retained'])||($zone['connectivity']??null)!=='ONLINE'||self::demandLevel($zone['heating_demand']??null)===null)return null;
        $raw=$zone['heating_demand_at']??null;
        $provider=is_int($raw)?$raw:(is_string($raw)&&$raw!==''?strtotime($raw):false);
        if($provider===false||$provider<=0||$provider>$now)return null;
        $at=$zone['heating_demand_observed_at']??$provider;
        return is_int($at)&&$at>0&&$at<=$now&&$at+$age>$now?$at:null;
    }

    /** Never carry forward control settings, connectivity or removed inventory. */
    public static function retainInventory(array $homes, array $previous): array
    {
        $byHome = [];
        foreach ($previous as $home) $byHome[(string)$home['id']] = $home['zone_states'] ?? [];
        foreach ($homes as &$home) {
            foreach ($home['zones'] as $zone) {
                $id = $zone['id'];
                $state = $home['zone_states'][$id] ?? [];
                $home['zone_states'][$id] = self::retainSensors($state, $byHome[(string)$home['id']][$id] ?? []);
            }
        }
        unset($home);
        return $homes;
    }

    /** Gateway display mapping, not a documented provider threshold. */
    private static function demandLevel(mixed $value): ?int
    {
        if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > 100) return null;
        return match (true) { (float) $value === 0.0 => 0, $value <= 33 => 1, $value <= 66 => 2, default => 3 };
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
                $result[] = $entity + ['provider' => 'tado_gen1', 'home_id' => $home['id'], 'home_name' => $home['name'], 'cache_at' => $home['cache_at'] ?? $inventory['cache_at']];
            }
        }
        return $result;
    }
}
