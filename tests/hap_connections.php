<?php
require __DIR__.'/../src/HapConnections.php';
require __DIR__.'/../src/Measurements.php';
use Climate\HapConnections as H;
use Climate\HapInventory as I;
use Climate\Measurements as M;
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$now=1000;$homes=[['account_id'=>'1','id'=>'home','devices'=>[['serial'=>'IB1','type'=>'IB01'],['serial'=>'RU1','zones'=>[['id'=>'zone']]]],'zones'=>[['id'=>'zone','temperature'=>19,'temperature_at'=>gmdate('c',900),'humidity'=>45,'heating_demand'=>35,'provider_enabled'=>false,'data_stale'=>true]]]];
$reading=['serial'=>'RU1','aid'=>2,'account_id'=>'4','bridge_id'=>'00:11:22:33:44:55','bridge_serial'=>'IB1','bridge_manufacturer'=>'tado GmbH','manufacturer'=>'tado°','observed_at'=>950,'temperature'=>21,'humidity'=>52];
$standalone=H::scope($homes,[$reading])[0];check(!$standalone['integrated']&&$standalone['serial']!=='RU1'&&$standalone['physical_serial']==='RU1','Standalone isolation');
check(H::scope($homes,[$reading,array_replace($reading,['account_id'=>'5'])])[0]['serial']!==H::scope($homes,[array_replace($reading,['account_id'=>'5'])])[0]['serial'],'Account isolation');
$linked=$reading+['cloud_account_id'=>'1','cloud_bridge_serial'=>'IB1'];$valid=H::scope($homes,[$linked]);check($valid[0]['integrated']&&$valid[0]['serial']==='RU1','Verified match');
foreach(['manufacturer'=>'Other','bridge_manufacturer'=>'Other','cloud_account_id'=>'9','cloud_bridge_serial'=>'IB2'] as $k=>$v)check(!H::scope($homes,[array_replace($linked,[$k=>$v])])[0]['integrated'],'Reject '.$k);
$duplicate=array_replace($linked,['aid'=>3]);check(!H::scope($homes,[$linked,$duplicate])[0]['integrated'],'Ambiguous serial on same bridge');
check(I::merge(['homes'=>$homes],[$standalone],$now,true)['homes'][0]['zones'][0]['temperature']===19,'Standalone never affects cloud');
$z=I::merge(['homes'=>$homes],$valid,$now,true)['homes'][0]['zones'][0];check($z['temperature']===21&&$z['heating_demand']===35,'Fresh local fallback; do not synthesize heating demand');
check(M::zone($z,[],$now)['room_temperature']['value']===21.0,'Fresh HAP independent of cloud pause');
check(M::zone($z,[],$now+301)['room_temperature']['value']===null,'Expired HAP not fresh');
$valid2=H::scope($homes,[$linked,array_replace($linked,['observed_at'=>980,'temperature'=>22])]);check(I::merge(['homes'=>$homes],$valid2,$now,true)['homes'][0]['zones'][0]['temperature']===22,'Freshest verified observation');
check(H::uniqueBridge($homes,['manufacturer'=>'tado GmbH','serial'=>'IB1'])===['account_id'=>'1','serial'=>'IB1'],'Legacy unique bridge identity');
check(H::uniqueBridge($homes,['manufacturer'=>'Other','serial'=>'IB1'])===null,'Reject manufacturer mismatch');
check(H::uniqueBridge(array_merge($homes,$homes),['manufacturer'=>'tado GmbH','serial'=>'IB1'])===null,'Reject ambiguity');
$raw=['diagnostics'=>['original_accessories'=>[['aid'=>1,'services'=>[['type'=>'3E','characteristics'=>[['type'=>'20','value'=>'tado GmbH'],['type'=>'30','value'=>'IB1']]]]]]]];check(H::identity($raw,1)['serial']==='IB1','Authenticated accessory metadata');
echo "HAP connection identity, standalone isolation and fallback tests passed\n";
