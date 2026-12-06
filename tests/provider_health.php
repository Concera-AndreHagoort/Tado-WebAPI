<?php

declare(strict_types=1);
require __DIR__.'/../src/ProviderHealth.php';
use Climate\ProviderHealth;
function check(bool $condition): void { if (!$condition) throw new RuntimeException('Provider health assertion failed'); }
$now=1800000000;
$row=['token_box'=>'opaque','cache_at'=>$now-60,'quota_day'=>gmdate('Y-m-d',$now),'quota_used'=>20,'cache_json'=>'[{"id":1,"zones":[{"id":1}],"devices":[]}]'];
$h=fn($r,$failure=[])=>ProviderHealth::describe($r,100,$now,$failure);
check($h($row)['status']==='operational');
check($h(array_replace($row,['token_box'=>null]))['status']==='disconnected');
check($h(array_replace($row,['cache_at'=>0]))['status']==='stale');
$full=array_replace($row,['quota_used'=>100]);
check($h($full)['status']==='budget_exhausted' && $h($full)['next_refresh_at']>$now);
$rate=['reason'=>'Tado request limit reached; cloud requests paused until the next UTC day','at'=>$now-5];
check($h($full,$rate)['status']==='rate_limited');
check($h(array_replace($full,['quota_day'=>gmdate('Y-m-d',$now-86400)]),$rate)['status']==='operational');
check($h($row,['reason'=>'Tado API returned HTTP 401','at'=>$now])['status']==='authorization_failed');
$failed=$h($row,['reason'=>'Tado network request failed','at'=>$now,'retry_at'=>$now+300]);
check($failed['status']==='refresh_failed' && $failed['next_refresh_at']===$now+300 && $failed['retry_is_monitoring_only']);
check($h($row,['reason'=>'Tado network request failed','at'=>$now-100])['status']==='operational');
foreach(['[]','null','broken','[{"id":1,"zones":[],"devices":[]}]'] as $cache)check($h(array_replace($row,['cache_json'=>$cache]))['status']==='incomplete_inventory');
check($h(array_replace($row,['cache_json'=>'[{"id":1,"zones":[],"devices":[]},{"id":2,"zones":[{"id":1}],"devices":[]}]']))['status']==='operational');
check($h(array_replace($row,['cache_json'=>'[]','enabled'=>0]))['status']==='disabled');
$rejected=['reason'=>'Tado omitted a previously populated home; previous inventory retained','at'=>$now,'retry_at'=>$now+300];
check($h($row,$rejected)['status']==='incomplete_inventory'&&$h($row,$rejected)['next_refresh_at']===$now+300);
$dir=sys_get_temp_dir().'/cg-health-'.bin2hex(random_bytes(8)); mkdir($dir,0700);putenv('STATE_DIRECTORY='.$dir);
try {
    ProviderHealth::record('1','2','Tado network request failed');
    check(ProviderHealth::read('1','2')['reason']==='Tado network request failed');
    check(ProviderHealth::read('1','3')===[] && ProviderHealth::read('2','2')===[]);
    ProviderHealth::record('1','2',null); check(ProviderHealth::read('1','2')===[]);
    check(ProviderHealth::path('../1','2')===null);
} finally {foreach(glob($dir.'/*') as $f)unlink($f);rmdir($dir);putenv('STATE_DIRECTORY');}
echo "Provider health tests passed\n";
