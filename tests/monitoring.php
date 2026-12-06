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

$zone['power'] = 'ON';
$zone['target_temperature'] = 21;
if (Monitoring::classify($zone, 10860, .2, .2) !== 'in_range') throw new RuntimeException('Unchanged temperature excluded');
$zone['connectivity'] = 'OFFLINE';
if (Monitoring::classify($zone, 10860, .2, .2) !== null) throw new RuntimeException('Offline temperature included');
$zone['connectivity'] = 'ONLINE';
$zone['temperature_at'] = null;
if (Monitoring::classify($zone, 10860, .2, .2) !== null) throw new RuntimeException('Missing timestamp included');
$zone['temperature_at'] = gmdate('c', 10861);
if (Monitoring::classify($zone, 10860, .2, .2) !== null) throw new RuntimeException('Future timestamp included');
$zone['temperature_at'] = gmdate('c', 60);
$zone['temperature'] = null;
if (Monitoring::classify($zone, 10860, .2, .2) !== null) throw new RuntimeException('Missing value included');
echo "Unchanged temperature classification tests passed\n";
$zone['temperature'] = 21.2;
$zone['temperature_retained'] = true;
if (Monitoring::classify($zone,10860,.2,.2) !== null) throw new RuntimeException('Retained temperature credited as observed');
$zone['temperature_retained'] = false;
if (Monitoring::classify($zone,10860,.2,.2) !== 'in_range') throw new RuntimeException('Recovered temperature not credited');
echo "Retained temperature KPI tests passed\n";
