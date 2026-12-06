<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Topology.php';
require_once __DIR__.'/../src/Measurements.php';
use Climate\TopologyLayout as L;
function check(bool $ok,string $why): void{if(!$ok)throw new RuntimeException($why);}
function n(string $id,string $type,string $name,?string $parent,?string $source=null): array{return compact('id','type','name','parent','source');}
function l(string $id,string $from,string $to):array{return ['id'=>$id,'kind'=>'serves','from'=>$from,'to'=>$to,'role'=>'','priority'=>200,'max_age_seconds'=>null];}
$old=['nodes'=>[n('h','home','Home',null),n('f','floor','ET0','h'),n('g','floor','ET1','h'),n('r','room','Kitchen','f'),n('s','room','Living','f'),n('z','zone','Kitchen','f','tado-zone:1:2'),n('d','device','Serial','r','tado-serial:Serial'),n('q','device','Q','z','tado-serial:Q'),n('i','installation','Boiler','h')],'links'=>[l('a','d','r'),l('b','q','z')]];
$discovery=[['serial'=>'Serial','name'=>'Kitchen sensor','cloud'=>true,'hap'=>false],['serial'=>'Q','name'=>'Kitchen valve','cloud'=>true,'hap'=>false],['serial'=>'New','name'=>'New sensor','cloud'=>false,'hap'=>true]];
$doc=L::normalize($old);check($doc['legacy_layout']===$old,'Legacy topology retained');check(L::normalize($doc)===$doc,'Idempotent normalization');$view=L::view($old,$discovery,[]);check(count($view['nodes'])===5,'Only physical locations');$ds=array_column($view['devices'],null,'serial');check($ds['Serial']['name']==='Kitchen sensor'&&$ds['Serial']['assignments']===['r'],'Readable name and existing assignment');check($ds['Q']['assignments']===['r'],'Zone assignment preserved');check(!$ds['New']['assignments'],'New discovery unassigned');
$doc=L::change($doc,['op'=>'physical_assign','id'=>'serial:New','to'=>'s'],$discovery,[]);$ds=array_column(L::view($doc,$discovery,[])['devices'],null,'serial');$id=$ds['New']['id'];check($ds['New']['assignments']===['s'],'Assign from discovery');
$doc=L::change($doc,['op'=>'physical_move','id'=>'s','parent'=>'g'],$discovery,[]);$v=L::view($doc,$discovery,[]);check(array_column($v['nodes'],null,'id')['s']['parent']==='g','Move room');check(array_column($v['devices'],null,'id')[$id]['assignments']===['s'],'Room move keeps device');
$doc=L::change($doc,['op'=>'physical_duplicate','id'=>'g','name'=>'Copy','rooms'=>true,'devices'=>true],$discovery,[]);$v=L::view($doc,$discovery,[]);$copy=array_values(array_filter($v['nodes'],fn($n)=>$n['name']==='Copy'))[0]['id'];$room=array_values(array_filter($v['nodes'],fn($n)=>$n['parent']===$copy))[0];check(in_array($room['id'],array_column($v['devices'],null,'id')[$id]['assignments'],true),'Copied assignment is same physical device');
$doc=L::change($doc,['op'=>'physical_unassign','id'=>$id,'from'=>'s'],$discovery,[]);check(array_column(L::view($doc,$discovery,[])['devices'],null,'id')[$id]['assignments']===[$room['id']],'Unassign one relation only');
$doc=L::change($doc,['op'=>'physical_duplicate','id'=>'r','name'=>'Empty room','devices'=>false],$discovery,[]);$v=L::view($doc,$discovery,[]);$empty=array_values(array_filter($v['nodes'],fn($n)=>$n['name']==='Empty room'))[0];check(!array_filter($v['devices'],fn($d)=>in_array($empty['id'],$d['assignments'],true)),'Default empty room copy');
try{L::change($doc,['op'=>'physical_assign','id'=>$id,'to'=>'f'],$discovery,[]);throw new RuntimeException('Floor assignment accepted');}catch(InvalidArgumentException $e){}
try{L::change($doc,['op'=>'physical_delete','id'=>'f'],$discovery,[]);throw new RuntimeException('Nonempty floor deleted');}catch(InvalidArgumentException $e){}
$doc=L::change($doc,['op'=>'physical_move','id'=>$empty['id'],'parent'=>'f','before'=>'r'],$discovery,[]);$rooms=array_values(array_filter(L::view($doc,$discovery,[])['nodes'],fn($n)=>$n['parent']==='f'));check($rooms[0]['id']===$empty['id'],'Persistent order');
$doc=L::change($doc,['op'=>'physical_delete','id'=>$room['id']],$discovery,[]);check(array_column(L::view($doc,$discovery,[])['devices'],null,'id')[$id]['assignments']===[],'Delete room retains discovered identity');
$homes=[['id'=>'1','name'=>'Provider home','zones'=>[['id'=>'tado_gen1:1:8','name'=>'Study']],'devices'=>[['serial'=>'Other','zones'=>[['id'=>'tado_gen1:1:8','name'=>'Study']]]]]];
$discovery[]=['serial'=>'Other','name'=>'Study sensor','cloud'=>true,'hap'=>false];
$doc=L::change($doc,['op'=>'physical_import_rooms','id'=>'g','home_id'=>'1'],$discovery,[],$homes);$v=L::view($doc,$discovery,[]);$study=array_values(array_filter($v['nodes'],fn($n)=>$n['name']==='Study'))[0];check($study['parent']==='g','Import provider rooms into selected floor');check(array_column($v['devices'],null,'serial')['Other']['assignments']===[$study['id']],'Imported device assigned');
check(L::change($doc,['op'=>'physical_import_rooms','id'=>'g','home_id'=>'1'],$discovery,[],$homes)===$doc,'Import idempotent');
// Only provider-verified bridges may be assigned to floors; identity survives discovery loss.
$discovery[]=['serial'=>'IB123','name'=>'Main bridge','device_type'=>'IB01','cloud'=>true,'hap'=>false];
$doc=L::change($doc,['op'=>'physical_assign','id'=>'serial:IB123','to'=>'f'],$discovery,[]);
$bridge=array_column(L::view($doc,$discovery,[])['devices'],null,'serial')['IB123'];check($bridge['can_assign_floor']&&$bridge['assignments']===['f'],'Bridge assigned to floor');
$bridgeId=$bridge['id'];$offline=array_values(array_filter($discovery,fn($d)=>$d['serial']!=='IB123'));
$bridge=array_column(L::view($doc,$offline,[])['devices'],null,'serial')['IB123'];check($bridge['can_assign_floor']&&$bridge['assignments']===['f'],'Bridge floor assignment survives discovery loss');
$doc=L::change($doc,['op'=>'physical_assign','id'=>$bridgeId,'from'=>'f','to'=>'g'],$offline,[]);
check(array_column(L::view($doc,$offline,[])['devices'],null,'serial')['IB123']['assignments']===['g'],'Move bridge between floors');
$doc=L::change($doc,['op'=>'physical_duplicate','id'=>'g','name'=>'Bridge floor copy','rooms'=>false,'devices'=>true],$offline,[]);$v=L::view($doc,$offline,[]);$copy=array_values(array_filter($v['nodes'],fn($n)=>$n['name']==='Bridge floor copy'))[0]['id'];check(in_array($copy,array_column($v['devices'],null,'serial')['IB123']['assignments'],true),'Copy floor bridge assignment only');
$doc=L::change($doc,['op'=>'physical_unassign','id'=>$bridgeId],$offline,[]);check(array_column(L::view($doc,$offline,[])['devices'],null,'serial')['IB123']['assignments']===[],'Unassign bridge from all floors');
$doc=L::change($doc,['op'=>'physical_device_name','id'=>$id,'name'=>'Internet Bridge'],$discovery,[]);
try{L::change($doc,['op'=>'physical_assign','id'=>$id,'to'=>'f'],$discovery,[]);throw new RuntimeException('Renamed sensor accepted on floor');}catch(InvalidArgumentException $e){}
echo "Physical topology tests passed\n";
