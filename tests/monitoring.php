<?php
require __DIR__ . '/../src/Monitoring.php';
use Climate\Monitoring;
$result = Monitoring::summarize([['at'=>0,'value'=>'online'],['at'=>60,'value'=>'offline'],['at'=>120,'value'=>'online'],['at'=>600,'value'=>'online']], 0, 600);
if ($result['availability_percentage'] != 50.0 || $result['unknown_seconds'] !== 480) {
    throw new RuntimeException('Availability calculation failed');
}
$zone = ['power'=>'ON','connectivity'=>'ONLINE','temperature'=>21.2,'target_temperature'=>21,'temperature_at'=>'1970-01-01T00:01:00Z'];
if (Monitoring::classify($zone, 60, .2, .2) !== 'in_range') {
    throw new RuntimeException('Tolerance boundary failed');
}
echo "Monitoring tests passed\n";
$zone['target_temperature'] = 8.5;
if (Monitoring::classify($zone, 60, .2, .2) !== null) throw new RuntimeException('Low target exclusion failed');
if (Monitoring::classify($zone, 60, .2, .2, 5) !== 'above') throw new RuntimeException('Configurable comfort minimum failed');
$zone['power'] = 'OFF';
if (Monitoring::classify($zone, 60, .2, .2, 5) !== null) throw new RuntimeException('OFF exclusion failed');
