<?php

declare(strict_types=1);
require __DIR__ . '/../src/Inventory.php';
$fixture = ['homes' => [['id' => 1, 'name' => 'Test', 'zones' => [['id' => 2, 'name' => 'Room']], 'zone_states' => [2 => ['setting' => ['power' => 'OFF'], 'sensorDataPoints' => ['insideTemperature' => ['celsius' => 19.5]]]]]]];
$result = Climate\Inventory::project($fixture, 123);
$zone = $result['homes'][0]['zones'][0];
if ($zone['temperature'] !== 19.5 || $zone['target_temperature'] !== null || $zone['id'] !== 'tado_gen1:1:2' || $result['cache_at'] !== 123) {
    throw new RuntimeException('Inventory projection failed');
}
$fixture['homes'][0]['zone_states'][2]['overlay'] = ['termination' => ['type' => 'TIMER', 'durationInSeconds' => 3600]];
$zone = Climate\Inventory::project($fixture, 123)['homes'][0]['zones'][0];
if ($zone['overlay_duration_seconds'] !== 3600) throw new RuntimeException('Timer duration projection failed');
echo "Inventory tests passed\n";

$fixture['homes'][0]['devices'] = [['serialNo'=>'A','deviceType'=>'VA02','connectionState'=>['value'=>true]]];
$fixture['homes'][0]['zone_states'][2]['sensorDataPoints']['insideTemperature']['celsius'] = '19.5';
$result = Climate\Inventory::project($fixture, 123);
$result['homes'][0]['zones'][0]['control_enabled'] = true;
$zones = Climate\Inventory::entities($result, 'zones');
$devices = Climate\Inventory::entities($result, 'devices');
if (count($zones) !== 1 || $zones[0]['id'] !== 'tado_gen1:1:2' || $zones[0]['temperature'] !== 19.5 || $zones[0]['provider'] !== 'tado_gen1' || $zones[0]['home_id'] !== '1' || $zones[0]['cache_at'] !== 123 || $zones[0]['mode'] !== 'off' || !in_array('temperature.write', $zones[0]['capabilities'], true)) throw new RuntimeException('Public zone projection failed');
if (count($devices) !== 1 || $devices[0]['id'] !== 'tado_gen1:1:A' || $devices[0]['control_enabled'] !== false || isset($devices[0]['temperature']) || in_array('temperature.write', $devices[0]['capabilities'], true)) throw new RuntimeException('Public device projection failed');
$result['homes'][0]['zones'][0]['control_enabled'] = false;
if (in_array('temperature.write', Climate\Inventory::entities($result, 'zones')[0]['capabilities'], true)) throw new RuntimeException('Read-only zone capability failed');
if (Climate\Inventory::entities(['homes'=>[], 'cache_at'=>0], 'zones') !== []) throw new RuntimeException('Empty inventory failed');
echo "Public inventory projection tests passed\n";
