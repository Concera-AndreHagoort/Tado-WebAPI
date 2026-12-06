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

$prior = ['sensorDataPoints'=>['insideTemperature'=>['celsius'=>19.5,'timestamp'=>'2026-01-01T00:00:00Z'],'humidity'=>['percentage'=>40,'timestamp'=>'2026-01-01T00:00:00Z']], 'link'=>['state'=>'ONLINE'],'setting'=>['power'=>'ON']];
$missing = Climate\Inventory::retainSensors(['sensorDataPoints'=>['humidity'=>['percentage'=>0]]], $prior);
if ($missing['sensorDataPoints']['insideTemperature'] !== $prior['sensorDataPoints']['insideTemperature'] || $missing['_retained_sensors'] !== ['insideTemperature'=>true] || isset($missing['link'], $missing['setting']) || $missing['sensorDataPoints']['humidity']['percentage'] !== 0) throw new RuntimeException('Retained sensor provenance failed');
$recovered = Climate\Inventory::retainSensors($prior, $missing);
if (isset($recovered['_retained_sensors'])) throw new RuntimeException('Sensor recovery failed');
$homes = [['id'=>1,'name'=>'A','zones'=>[['id'=>2,'name'=>'R']], 'zone_states'=>[2=>$prior]]];
$new = [['id'=>1,'name'=>'A','zones'=>[['id'=>2,'name'=>'R'],['id'=>3,'name'=>'New']], 'zone_states'=>[]],['id'=>4,'name'=>'B','zones'=>[['id'=>2,'name'=>'Other']], 'zone_states'=>[]]];
$merged = Climate\Inventory::retainInventory($new,$homes);
$projected = Climate\Inventory::project(['homes'=>$merged],123);
if ($projected['homes'][0]['zones'][0]['temperature'] !== 19.5 || !$projected['homes'][0]['zones'][0]['temperature_retained'] || $projected['homes'][0]['zones'][0]['connectivity'] !== null || $projected['homes'][0]['zones'][1]['temperature'] !== null || $projected['homes'][1]['zones'][0]['temperature'] !== null) throw new RuntimeException('Inventory retention isolation failed');
if (Climate\Inventory::retainInventory([], $homes) !== []) throw new RuntimeException('Removed homes resurrected');
echo "Sensor retention tests passed\n";

// Membership is explicit, scoped to the home and deduplicated by zone ID.
$member = ['serialNo'=>'A'];
$fixture = ['homes'=>[
    ['id'=>1,'name'=>'First','zones'=>[
        ['id'=>2,'name'=>'Living room','devices'=>[$member,$member,['serialNo'=>'B']]],
        ['id'=>3,'name'=>'Kitchen','devices'=>[$member]],
    ],'devices'=>[$member,['serialNo'=>'B'],['serialNo'=>'C']]],
    ['id'=>4,'name'=>'Second','zones'=>[['id'=>2,'name'=>'Other']],'devices'=>[$member]],
]];
$result = Climate\Inventory::project($fixture,123);
$devices = Climate\Inventory::entities($result,'devices');
if ($devices[0]['zones'] !== [['id'=>'tado_gen1:1:2','name'=>'Living room'],['id'=>'tado_gen1:1:3','name'=>'Kitchen']] || $devices[0]['room_name'] !== null) throw new RuntimeException('Multiple device memberships failed');
if ($devices[1]['room_name'] !== 'Living room' || count($devices[1]['zones']) !== 1) throw new RuntimeException('Single device membership failed');
foreach ([$devices[2],$devices[3]] as $device) if ($device['zones'] !== [] || $device['room_name'] !== null) throw new RuntimeException('Unknown or cross-home membership failed');
foreach ($devices as $device) if ($device['control_enabled'] !== false) throw new RuntimeException('Device read-only policy changed');
unset($fixture['homes'][0]['zones'][0]['devices']);
$updated = Climate\Inventory::project($fixture,124)['homes'][0]['devices'];
if ($updated[0]['room_name'] !== 'Kitchen' || $updated[1]['room_name'] !== null) throw new RuntimeException('Removed device membership retained');
echo "Device room membership tests passed\n";

foreach ([[null,null,null], [0,0,'NONE'], [.1,1,'LOW'], [33,1,'LOW'], [33.1,2,'MEDIUM'], [66,2,'MEDIUM'], [66.1,3,'HIGH'], [100,3,'HIGH'], [-1,null,null], [101,null,null], ['bad',null,null], ['75',3,'HIGH']] as [$demand,$level,$label]) {
    $data=['homes'=>[['id'=>1,'name'=>'H','zones'=>[['id'=>2,'name'=>'R']],'zone_states'=>[2=>['activityDataPoints'=>['heatingPower'=>['percentage'=>$demand,'timestamp'=>'2026-11-29T06:21:48Z']]]]]]];
    $inventory=Climate\Inventory::project($data,123);
    $zone=Climate\Inventory::entities($inventory,'zones')[0];
    if ($zone['heating_demand_level'] !== $level || $zone['heating_demand_label'] !== $label || $zone['heating_demand'] !== ($level === null ? null : $demand + 0) || $zone['heating_demand_at'] !== '2026-11-29T06:21:48Z') throw new RuntimeException('Heating demand projection failed');
}
echo "Heating demand level tests passed\n";

// Identical room names in different homes must retain distinct identities and full data.
$fixture = ['homes'=>[
    ['id'=>2348314,'name'=>'Etage 1','zones'=>[['id'=>1,'name'=>'Kamer 1','devices'=>[['serialNo'=>'A']]]], 'devices'=>[['serialNo'=>'A']], 'zone_states'=>[1=>['sensorDataPoints'=>['insideTemperature'=>['celsius'=>20.2]],'setting'=>['power'=>'ON']]],'account_id'=>'1','cache_at'=>123],
    ['id'=>2348318,'name'=>'Zolder','zones'=>[['id'=>1,'name'=>'Kamer 1','devices'=>[['serialNo'=>'B']]]], 'devices'=>[['serialNo'=>'B']], 'account_id'=>'2','cache_at'=>124],
]];
$inventory = Climate\Inventory::project($fixture,123);
foreach ($inventory['homes'] as &$home) {
    foreach (['zones','devices'] as $kind) {
        foreach ($home[$kind] as $entity) {
            if ($entity['home_id'] !== $home['id'] || $entity['home_name'] !== $home['name']) throw new RuntimeException('Nested home metadata mismatch');
        }
    }
    $home['zones'][0]['temperature_forecast'] = ['status'=>'estimated','hours'=>[['hours'=>1,'temperature_c'=>20.3]]];
    $home['zones'][0]['control_enabled'] = true;
}
unset($home);
foreach (['zones','devices'] as $kind) {
    $flat = Climate\Inventory::entities($inventory,$kind);
    if (count($flat)!==2 || $flat[0]['id']===$flat[1]['id']) throw new RuntimeException('Entity identity collision');
    foreach ($flat as $i=>$entity) {
        $nested = $inventory['homes'][$i][$kind][0];
        foreach ($nested as $key=>$value) {
            if ($key==='capabilities') continue; // Flat projection adds role-based capabilities.
            if (!array_key_exists($key,$entity) || $entity[$key]!==$value) throw new RuntimeException('Existing entity field lost: '.$key);
        }
    }
    $filtered = $inventory;
    $filtered['homes'] = [$inventory['homes'][1]];
    if (Climate\Inventory::entities($filtered,$kind)!==[$flat[1]]) throw new RuntimeException('Home filter projection mismatch');
}
echo "Nested and flat home metadata tests passed\n";

foreach (['IB01','BR02','BR01','WR01'] as $type) {
    if (Climate\Inventory::batteryPowered($type,'NORMAL')) throw new RuntimeException('Mains battery placeholder leaked: '.$type);
}
foreach (['SU02','SU02B','RU02','VA02'] as $type) {
    if (!Climate\Inventory::batteryPowered($type,null)) throw new RuntimeException('Known battery device missing: '.$type);
}
if (Climate\Inventory::batteryPowered('unknown',null)||!Climate\Inventory::batteryPowered('unknown','LOW')) throw new RuntimeException('Unknown battery capability');
$fixture=['homes'=>[['id'=>1,'name'=>'Home','devices'=>[['serialNo'=>'IB1','deviceType'=>'IB01','batteryState'=>'NORMAL'],['serialNo'=>'BR1','deviceType'=>'BR02','batteryState'=>'NORMAL'],['serialNo'=>'SU1','deviceType'=>'SU02','batteryState'=>null]]]]];
$ds=Climate\Inventory::project($fixture,123)['homes'][0]['devices'];
if($ds[0]['battery_powered']||$ds[1]['battery_powered']||$ds[0]['battery']!==null||$ds[1]['battery']!==null||!$ds[2]['battery_powered'])throw new RuntimeException('Battery projection failed');
echo "Battery capability tests passed\n";

// A fresh successful read confirms a numeric demand even when the provider timestamp has not changed.
$now=2000000000;$state=['activityDataPoints'=>['heatingPower'=>['percentage'=>0,'timestamp'=>gmdate('c',$now-3600)]],'link'=>['state'=>'ONLINE']];
$read=Climate\Inventory::observeDemand($state,$now-10);
$fixture=['homes'=>[['id'=>1,'name'=>'H','zones'=>[['id'=>2,'name'=>'R']],'zone_states'=>[2=>$read]]]];
$z=Climate\Inventory::project($fixture,$now-10)['homes'][0]['zones'][0];
if($z['heating_demand']!==0||$z['heating_demand_at']!==$state['activityDataPoints']['heatingPower']['timestamp']||Climate\Inventory::demandObservation($z,$now,300)!==$now-10)throw new RuntimeException('Unchanged confirmed zero');
foreach([['heating_demand_observed_at'=>$now-301],['heating_demand_at'=>gmdate('c',$now+10)],['heating_demand_at'=>null],['connectivity'=>'OFFLINE'],['provider_enabled'=>false],['heating_demand'=>null],['heating_demand_retained'=>true],['data_stale'=>true],['heating_demand_observed_at'=>null]] as $change)if(Climate\Inventory::demandObservation(array_replace($z,$change),$now,300)!==null)throw new RuntimeException('Invalid observation accepted: '.json_encode($change));
if(isset(Climate\Inventory::observeDemand(['_heating_demand_observed_at'=>$now-1],$now)['_heating_demand_observed_at']))throw new RuntimeException('Missing demand was restamped');
