<?php
declare(strict_types=1);
require_once __DIR__.'/../src/HttpProvider.php';
use Climate\HttpProvider;
function check(bool $ok,string $why): void{if(!$ok)throw new RuntimeException($why);}
function reject(callable $fn): void{try{$fn();}catch(Throwable $e){return;}throw new RuntimeException('Expected rejection');}
$now=1796560000;
$body=['url'=>'https://example.com/weather','mappings'=>[['path'=>'/current/temperature','name'=>'Outside temperature','quantity'=>'temperature','factor'=>5/9,'offset'=>-160/9,'role'=>'outside_temperature','timestamp_path'=>'/current/time'],['path'=>'/current/status','name'=>'Running','quantity'=>'status','value_map'=>['ON'=>1,'OFF'=>0]],['path'=>'/future/*/temperature','name'=>'Forecast','quantity'=>'temperature','forecast'=>true,'timestamp_path'=>'/future/*/at']]];
$s=HttpProvider::settings($body);$data=['current'=>['temperature'=>50,'time'=>$now-1,'status'=>'ON'],'future'=>[['temperature'=>4,'at'=>$now+3600],['temperature'=>3,'at'=>$now+7200],['temperature'=>2,'at'=>$now-60]]];
$m=HttpProvider::metrics($data,$s['mappings'],$now);check(count($m)===2,'current channels');check(abs($m[0]['value']-10)<0.00001&&$m[0]['observed_at']===$now-1,'Fahrenheit conversion and source timestamp');check($m[1]['value']===1.0,'value map');$f=HttpProvider::forecasts($data,$s['mappings'],$now);check(count($f)===1&&count($f[0]['points'])===2,'separate future samples');
$parallel=HttpProvider::settings(['url'=>'https://example.com','mappings'=>[['path'=>'/hourly/temperature/*','timestamp_path'=>'/hourly/time/*','name'=>'Hourly temperature','quantity'=>'temperature','forecast'=>true]]]);$f=HttpProvider::forecasts(['hourly'=>['temperature'=>[4,3],'time'=>[$now+3600,$now+7200]]],$parallel['mappings'],$now);check(count($f[0]['points'])===2,'parallel forecast arrays');check(HttpProvider::forecasts(['hourly'=>['temperature'=>[4,3],'time'=>[$now+3600]]],$parallel['mappings'],$now)===[],'reject mismatched arrays');
check(HttpProvider::value(['a/b'=>['~z'=>[10]]],'/a~1b/~0z/0')===10,'JSON pointer escapes');
$x=HttpProvider::parse('<root><value unit="C">12.3</value><row><at>1</at></row><row><at>2</at></row></root>','xml');check(HttpProvider::value($x,'/root/value/#text')==='12.3'&&HttpProvider::value($x,'/root/row/1/at')==='2','XML arrays and attributes');reject(fn()=>HttpProvider::parse('<!DOCTYPE x [<!ENTITY z SYSTEM "file:///etc/passwd">]><x>&z;</x>','xml'));
foreach(['127.0.0.1','169.254.169.254','100.64.0.1','0.0.0.0','192.0.2.1','192.168.3.6','224.0.0.1','::1'] as $ip)check(!HttpProvider::allowedIp($ip),'blocked '.$ip);check(HttpProvider::allowedIp('192.168.3.6',['192.168.3.6']),'explicit LAN address');check(!HttpProvider::allowedIp('127.0.0.1',['127.0.0.1']),'loopback cannot be allowlisted');check(HttpProvider::allowedIp('8.8.8.8'),'public IPv4');
foreach(['file:///etc/passwd','http://user:pass@example.com','http://2130706433','http://0x7f000001','http://127.1','https://example.com/#fragment'] as $url)reject(fn()=>HttpProvider::settings(['url'=>$url]));reject(fn()=>HttpProvider::settings(['url'=>'https://example.com','method'=>'POST']));reject(fn()=>HttpProvider::settings(['url'=>'https://example.com','headers'=>['Host'=>'localhost']]));reject(fn()=>HttpProvider::settings(['url'=>'https://example.com','headers'=>['X-Key'=>"x\r\nInjected: yes"]]));
$r=HttpProvider::redactedResponse(['secret'=>'abc','echo'=>'Bearer mysecret','temperature'=>5],HttpProvider::settings(['url'=>'https://example.com','headers'=>['Authorization'=>'Bearer mysecret']]));check($r['secret']==='[redacted]'&&$r['echo']==='[redacted]'&&$r['temperature']===5,'secret redaction');
check(HttpProvider::parse('{"x":12}','auto')['x']===12,'JSON auto detect');echo "Generic HTTP parser, measurement, forecast and destination policy tests passed\n";
// Presentation-only changes keep channel IDs; interpretation changes create a new channel.
$weather=['url'=>'https://example.com/weather?key=private','headers'=>['Authorization'=>'Bearer private'],'mappings'=>[
    ['path'=>'/dew','name'=>'Dew point','quantity'=>'dew_point','role'=>'dew_point'],
    ['path'=>'/rain','name'=>'Rain rate','quantity'=>'precipitation_rate','role'=>'precipitation_rate','factor'=>60],
    ['path'=>'/sun','name'=>'Solar irradiance','quantity'=>'solar_irradiance','role'=>'solar_irradiance'],
]];
$initial=HttpProvider::settings($weather);$changed=$initial;$changed['mappings'][0]['name']='Dew point renamed';$changed['mappings'][0]['tile_primary']=true;$next=HttpProvider::settings($changed);
check($next['mappings'][0]['key']===$initial['mappings'][0]['key'],'Rename/tile preferences retain measurement identity');
$changed['mappings'][0]['quantity']='temperature';$changed['mappings'][0]['role']='outside_temperature';$next=HttpProvider::settings($changed);check($next['mappings'][0]['key']!==$initial['mappings'][0]['key'],'Semantic edit creates a distinct channel');
$typed=HttpProvider::metrics(['dew'=>-2,'rain'=>0.1,'sun'=>240],$initial['mappings'],$now);check(count($typed)===3&&$typed[0]['value']===-2.0&&abs($typed[1]['value']-6)<1e-8&&$typed[2]['role']==='solar_irradiance','Typed weather data and conversion');
check(HttpProvider::metrics(['dew'=>-101,'rain'=>-1,'sun'=>-1],$initial['mappings'],$now)===[],'Invalid weather readings rejected');
echo "Weather typing and stable mapping identity passed\n";
