<?php

declare(strict_types=1);
require __DIR__ . '/../src/Inventory.php';
$fixture = ['homes' => [['id' => 1, 'name' => 'Test', 'zones' => [['id' => 2, 'name' => 'Room']], 'zone_states' => [2 => ['setting' => ['power' => 'OFF'], 'sensorDataPoints' => ['insideTemperature' => ['celsius' => 19.5]]]]]]];
$result = Climate\Inventory::project($fixture, 123);
$zone = $result['homes'][0]['zones'][0];
if ($zone['temperature'] !== 19.5 || $zone['target_temperature'] !== null || $zone['id'] !== 'tado_gen1:1:2' || $result['cache_at'] !== 123) {
    throw new RuntimeException('Inventory projection failed');
}
echo "Inventory tests passed\n";
