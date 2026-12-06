<?php
declare(strict_types=1);
require __DIR__.'/../src/DeviceTiles.php';
require __DIR__.'/../src/HttpProvider.php';
use Climate\DeviceTiles as D;
function check(bool $valid,string $label):void{if(!$valid)throw new RuntimeException($label);}
function invalid(callable $fn):void{try{$fn();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Invalid input accepted');}
check(D::validate(['device_key'=>'cloud:123:SU1','measurements'=>['target_temperature','temperature']])===['cloud:123:SU1',['target_temperature','temperature']],'Ordering retained');
check(D::validate(['device_key'=>'local:7:homey-meter','measurements'=>[]])[1]===[],'Explicit empty selection');
check(D::validate(['device_key'=>'local:7:homey-meter','measurements'=>null])[1]===null,'Restore automatic');
foreach([['device_key'=>'invalid','measurements'=>[]],['device_key'=>'cloud:1:SU1','measurements'=>['x','x']],['device_key'=>'local:7:x','measurements'=>['x'=>1]],['device_key'=>'local:7:x','measurements'=>[str_repeat('x',191)]]] as $b)invalid(fn()=>D::validate($b));
$b=['url'=>'https://example.com/weather','mappings'=>[['name'=>'Solar radiation','path'=>'/solar','quantity'=>'solar_irradiance','role'=>'solar_irradiance','tile_primary'=>true]]];
$a=Climate\HttpProvider::settings($b)['mappings'][0];$b['mappings'][0]['tile_primary']=false;$c=Climate\HttpProvider::settings($b)['mappings'][0];check($a['key']===$c['key']&&$a['tile_primary']===true&&$c['tile_primary']===false,'Changing tile display must not change measurement identity');
echo "Device tile selection validation and stable HTTP mapping identity passed\n";
