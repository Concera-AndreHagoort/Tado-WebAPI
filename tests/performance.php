<?php

declare(strict_types=1);
require __DIR__ . '/../src/Monitoring.php';
require __DIR__ . '/../src/Performance.php';
use Climate\Performance;
$rows = [];
foreach ([60 => true, 120 => false, 180 => false, 600 => true] as $at => $online) {
    $rows[] = ['at' => $at, 'inventory' => ['homes' => [['id' => '1', 'devices' => [['serial' => 'A', 'online' => $online]]]]]];
}
$r = Performance::report($rows, '1', 'A', 'device', 60, 600, .2, .2);
if ($r['metrics']['online'] !== 60 || $r['metrics']['offline'] !== 60 || $r['metrics']['unknown_seconds'] !== 420 || $r['observed_since'] !== 600) {
    throw new RuntimeException('Device report failed');
}
$r = Performance::report($rows, '2', 'A', 'device', 60, 600, .2, .2);
if ($r['metrics']['availability_percentage'] !== null) throw new RuntimeException('Missing entity failed');
echo "Performance tests passed\n";
$zone = ['id'=>'Z','power'=>'OFF','connectivity'=>'ONLINE','temperature'=>20.4,'temperature_at'=>gmdate('c',1000),'humidity'=>54,'humidity_at'=>gmdate('c',1000)];
$rows = [['at'=>1000,'inventory'=>['homes'=>[['id'=>'1','zones'=>[$zone]]]]]];
$r = Performance::report($rows,'1','Z','zone',900,1100,.2,.2);
if ($r['points'][0]['trend_temperature'] !== 20.4 || $r['points'][0]['humidity'] !== 54.0 || $r['points'][0]['temperature'] !== null) throw new RuntimeException('Inactive trend failed');
$rows[0]['at']=2000;
$r = Performance::report($rows,'1','Z','zone',900,2100,.2,.2);
if ($r['points'][0]['humidity'] !== 54.0 || $r['points'][0]['trend_temperature'] !== 20.4) throw new RuntimeException('Unchanged trend failed');
$rows[0]['at'] = 10000;
$r = Performance::report($rows,'1','Z','zone',9900,10100,.2,.2);
if ($r['points'][0]['humidity'] !== 54.0 || $r['points'][0]['trend_temperature'] !== 20.4) throw new RuntimeException('Hours-old trend failed');
$rows[0]['inventory']['homes'][0]['zones'][0]['connectivity'] = 'OFFLINE';
$r = Performance::report($rows,'1','Z','zone',9900,10100,.2,.2);
if ($r['points'][0]['humidity'] !== null || $r['points'][0]['trend_temperature'] !== null) throw new RuntimeException('Offline trend exclusion failed');
echo "Trend tests passed\n";

foreach ([[0,'ONLINE',0.0],[32,'ONLINE',32.0],[100,'ONLINE',100.0],[100,'OFFLINE',null],[null,'ONLINE',null],[101,'ONLINE',null]] as [$demand,$connection,$expected]) {
    $zone['heating_demand']=$demand; $zone['connectivity']=$connection;
    $rows=[['at'=>1000,'inventory'=>['homes'=>[['id'=>'1','zones'=>[$zone]]]]]];
    $r=Performance::report($rows,'1','Z','zone',900,1100,.2,.2);
    if ($r['points'][0]['trend_demand'] !== $expected) throw new RuntimeException('Demand trend projection failed');
}
echo "Heating demand trend tests passed\n";
