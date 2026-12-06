<?php
require __DIR__ . '/../src/Regulation.php';
use Climate\Regulation;
$p = [];
foreach ([0, 60, 120] as $at) $p[] = ['at'=>$at,'state'=>'in_range','temperature'=>21.1,'target'=>21.0,'demand'=>50];
$r = Regulation::calculate($p, 0, 120, 'zone', 60);
if (abs($r['mae_c']-.1)>1e-8 || $r['steady_seconds']!=60 || $r['steady_tir_percentage']!=100 || $r['mean_heating_demand_percentage']!=50) throw new RuntimeException('Tracking metrics failed');
$p = [];
foreach ([0=>'online',60=>'offline',120=>'online',180=>'offline',240=>'online'] as $at=>$state) $p[]=['at'=>$at,'state'=>$state];
$r=Regulation::calculate($p,0,240,'device');
if ($r['observed_failures']!==2 || $r['completed_repairs']!==2 || $r['mttr_seconds']!=60 || $r['mean_failure_interval_seconds']!=120) throw new RuntimeException('Reliability metrics failed');
echo "Regulation tests passed\n";
