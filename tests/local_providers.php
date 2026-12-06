<?php
declare(strict_types=1);
require __DIR__.'/../src/LocalProviders.php';
use Climate\LocalProviders as L;
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
function invalid(callable $f):void {try{$f();}catch(InvalidArgumentException|DomainException $e){return;}throw new RuntimeException('Invalid input accepted');}
$now=time();$date=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Amsterdam'));$gas=$date->modify('-1 hour');
$telegram="/TEST\\2METER\r\n\r\n0-0:96.1.1(41424344)\r\n0-0:1.0.0(".$date->format('ymdHis').($date->format('I')==='1'?'S':'W').")\r\n1-0:1.7.0(00.428*kW)\r\n1-0:2.7.0(00.000*kW)\r\n1-0:1.8.1(000100.100*kWh)\r\n1-0:1.8.2(000200.200*kWh)\r\n1-0:32.7.0(230.1*V)\r\n1-0:31.7.0(001*A)\r\n0-1:24.1.0(003)\r\n0-1:24.2.1(".$gas->format('ymdHis').($gas->format('I')==='1'?'S':'W').")(00042.123*m3)\r\n0-2:24.1.0(007)\r\n0-2:24.2.1(".$gas->format('ymdHis').($gas->format('I')==='1'?'S':'W').")(00099.123*m3)\r\n!";
$wire=$telegram.sprintf('%04X',L::crc($telegram))."\r\n";
$r=L::telegram($wire,$now);$m=array_column($r['metrics'],null,'key');check($r['device_key']==='homey-41424344','Identity');check($m['import_power']['value']===428.0&&$m['export_power']['value']===0.0,'kW to W and zero');check(abs($m['import_total']['value']-300.3)<1e-8,'Tariff total');check($m['gas_total_1']['observed_at']===$gas->getTimestamp(),'Gas timestamp');check(!isset($m['gas_total_2']),'Water not gas');check($m['voltage_l1']['value']===230.1,'Phase voltage');invalid(fn()=>L::telegram(str_replace('00.428','00.999',$wire),$now));invalid(fn()=>L::telegram('/TEST!0000',$now));
$s=L::shelly(['mac'=>'AABBCCDDEEFF','app'=>'WallDisplayXL'],['temperature:0'=>['tC'=>-275.1],'humidity:0'=>['rh'=>-2],'temperature:1'=>['tC'=>21.2],'humidity:1'=>['rh'=>52.1],'temperature:2'=>['tC'=>25,'errors'=>['no_sensor']],'illuminance:0'=>['lux'=>123]],$now);$m=array_column($s['metrics'],null,'key');check(count($m)===3&&isset($m['temperature:1.tC'],$m['humidity:1.rh'],$m['illuminance:0.lux']),'XL placeholders and errors skipped');check($s['device_key']==='shelly-AABBCCDDEEFF','Shelly MAC identity');$target=L::shelly(['mac'=>'AABBCCDDEEFF','app'=>'WallDisplay'],['thermostat:0'=>['target_C'=>21.5],'temperature:0'=>['tC'=>20.2]],$now);check(array_column($target['metrics'],'value','key')['thermostat:0.target_C']===21.5,'Shelly target temperature');
check(L::lanIp('192.168.3.8')==='192.168.3.8','Private LAN');foreach(['127.0.0.1','169.254.169.254','8.8.8.8','172.32.0.1'] as $ip)invalid(fn()=>L::lanIp($ip));
$settings=['kind'=>'shelly','host'=>'192.168.3.8','name'=>'Display','port'=>80,'interval_seconds'=>60,'password'=>'secret'];check(L::settings($settings)===$settings,'Settings');foreach(['host'=>'http://192.168.3.8','port'=>0,'interval_seconds'=>59,'kind'=>'other'] as $key=>$value)invalid(fn()=>L::settings(array_replace($settings,[$key=>$value])));
if(($argv[1]??'')==='telegram'){echo $wire;exit;}
echo "Local providers: DSMR CRC, tariff/phase units, source timestamps, gas type, Shelly invalid readings, identity and LAN validation passed\n";
// Header may contain '/' without marking a new telegram. Reject a bad CRC; allow explicit legacy version only.
$slash=str_replace('/TEST\\2METER','/TEST/2METER',$telegram);$slashWire=$slash.sprintf('%04X',L::crc($slash))."\r\n";
$stream="noise\r\n/unfinished\r\n".substr($slashWire,0,-6);check(L::p1Telegram($stream)===null,'Incomplete CRC retained');$stream.=substr($slashWire,-6);$extracted=L::p1Telegram($stream);check($extracted!==null&&L::telegram($extracted,$now)['device_key']==='homey-41424344','Embedded slash and fragmented CRC');
$legacy=str_replace("\r\n\r\n","\r\n1-3:0.2.8(30)\r\n",$telegram)."\r\n";check(L::telegram($legacy,$now)['device_key']==='homey-41424344','Explicit legacy DSMR 3 framing');invalid(fn()=>L::telegram($telegram."\r\n",$now));
echo "P1 framing, fragmented CRC, and explicit legacy version checks passed\n";
