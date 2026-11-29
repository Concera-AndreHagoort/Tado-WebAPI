<?php
require __DIR__.'/../src/HapInventory.php';
use Climate\HapInventory;
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$inv=['homes'=>[['zones'=>[['id'=>'zone','temperature'=>18,'humidity'=>42,'heating_demand'=>35]],'devices'=>[['serial'=>'A','zones'=>[['id'=>'zone']]]]]]];
$a=['serial'=>'A','observed_at'=>950,'temperature'=>20,'humidity'=>48,'target_state'=>0,'heating_state'=>0,'firmware'=>'215.1'];
$z=HapInventory::merge($inv,[$a],1000,true)['homes'][0]['zones'][0];
check($z['temperature']===20 && $z['heating_demand']===35 && $z['temperature_source']==='hap','Fresh HAP, preserve demand');
check(HapInventory::merge($inv,[$a],1000,false)['homes'][0]['zones'][0]['temperature']===18,'Opt in only');
check(HapInventory::merge($inv,[$a],1300,true)['homes'][0]['zones'][0]['temperature']===18,'Stale fallback');
check(HapInventory::merge($inv,[$a,$a],1000,true)['homes'][0]['zones'][0]['temperature']===18,'Duplicate fallback');
$inv['homes'][0]['zones'][0]['temperature_at']='1970-01-01T00:16:30Z';
check(HapInventory::merge($inv,[$a],1000,true)['homes'][0]['zones'][0]['temperature']===18,'Newer cloud wins');
$inv['homes'][0]['devices'][]=['serial'=>'IB1','type'=>'IB01'];
$a['bridge_id']='aa:bb:cc:dd:ee:ff'; $a['bridge_serial']='IB2';
$d=HapInventory::merge($inv,[$a],1000)['homes'][0]['devices'][0];
check($d['cloud_home_bridges']===['IB1'] && $d['bridge_association']==='mismatch','Cross-home bridge mismatch');
check($d['hap_sources'][0]['bridge_serial']==='IB2' && $d['hap_sources'][0]['fresh'],'Reporting bridge retained');
$b=$a; $b['bridge_serial']='IB1';
check(HapInventory::merge($inv,[$b],1000)['homes'][0]['devices'][0]['bridge_association']==='match','Matching bridge');
check(HapInventory::merge($inv,[$a],1300)['homes'][0]['devices'][0]['bridge_association']==='unknown','Stale source not treated as mismatch');
$b['bridge_id']='11:22:33:44:55:66';
$d=HapInventory::merge($inv,[$a,$b],1000,true)['homes'][0]['devices'][0];
check(count($d['hap_sources'])===2 && !isset($d['hap']),'Multiple sources visible without choosing ambiguous measurements');
check(HapInventory::bridgeSerial(['diagnostics'=>['original_accessories'=>[['aid'=>1,'services'=>[['type'=>'0000003E-0000-1000-8000-0026BB765291','characteristics'=>[['type'=>'00000030-0000-1000-8000-0026BB765291','value'=>'IB2']]]]]]]])==='IB2','Raw bridge identity');
check(HapInventory::bridgeSerial(['bridge_name'=>'IB2'])===null,'Do not infer serial from name');
echo "HAP merge and bridge association tests passed\n";
