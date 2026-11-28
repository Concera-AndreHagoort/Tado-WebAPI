<?php
require __DIR__.'/../src/Control.php';
use Climate\Control;
$a=Control::overlay(['mode'=>'manual','temperature'=>21.5,'override'=>'timer','minutes'=>120]);
if ($a['termination']['durationInSeconds']!==7200 || !Control::verified($a,['overlay'=>$a])) exit(1);
if (Control::verified($a,['overlay'=>null])) exit(1);
if (!Control::verified(null,['overlay'=>null])) exit(1);
try { Control::overlay(['mode'=>'manual','temperature'=>99,'override'=>'schedule']); exit(1); } catch (InvalidArgumentException $e) {}
foreach ([[], ['physical_control'=>['allowed_zones'=>[]]], ['physical_control'=>['enabled'=>true]]] as $config) {
    if (!Control::allowed($config, 'admin', 'HEATING') || !Control::allowed($config, 'operator', 'HEATING')) exit(1);
    if (Control::allowed($config, 'viewer', 'HEATING') || Control::allowed($config, 'admin', 'DEVICE') || Control::allowed($config, 'admin', null)) exit(1);
}
foreach ([false, null, 'false', 1] as $flag) {
    if (Control::enabled(['physical_control'=>['enabled'=>$flag]])) exit(1);
}
echo "Control tests passed\n";

$id = 'tado_gen1:1:2';
$command = Control::zoneCommand($id, 'setpoint', ['temperature'=>21.5]);
if ($command !== ['zone_id'=>$id,'mode'=>'manual','temperature'=>21.5,'override'=>'schedule']) throw new RuntimeException('Setpoint translation failed');
if (Control::zoneCommand($id, 'mode', ['mode'=>'off']) !== ['zone_id'=>$id,'mode'=>'off']) throw new RuntimeException('Off translation failed');
if (Control::zoneCommand($id, 'mode', ['mode'=>'schedule']) !== ['zone_id'=>$id,'mode'=>'schedule']) throw new RuntimeException('Schedule translation failed');
if (Control::zoneCommand($id, 'mode', ['mode'=>'heat','temperature'=>21,'override'=>'timer','minutes'=>30])['minutes'] !== 30) throw new RuntimeException('Timer translation failed');
foreach ([['1','setpoint',['temperature'=>21]],[$id,'mode',['mode'=>'heat']],[$id,'setpoint',['temperature'=>99]],[$id,'mode',['mode'=>'invalid']]] as $args) {
    try { Control::zoneCommand(...$args); throw new RuntimeException('Invalid command accepted'); } catch (InvalidArgumentException $e) {}
}
echo "Public zone command tests passed\n";
