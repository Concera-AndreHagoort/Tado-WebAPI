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
echo "HAP merge tests passed\n";
