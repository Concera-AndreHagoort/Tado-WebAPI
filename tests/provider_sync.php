<?php
declare(strict_types=1);
require_once __DIR__.'/../src/ProviderConfig.php';require_once __DIR__.'/../src/Accounts.php';require_once __DIR__.'/../src/MonitorRunner.php';
use Climate\ProviderSync;use Climate\ProviderConfig;use Climate\MonitorRunner;use Climate\ProviderHealth;
function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$c=ProviderConfig::load([]);check(ProviderSync::effective($c,[])['daily_request_limit']===90,'Default retained');
check(ProviderSync::effective($c,['daily_request_limit'=>'20000','minimum_refresh_interval'=>'120'])['daily_request_limit']===20000,'DB override');
foreach([[0,60],[1,59],[1,86401],[1000001,60],['90',60]] as [$limit,$interval]){try{ProviderSync::validate(['daily_request_limit'=>$limit,'minimum_refresh_interval'=>$interval]);throw new RuntimeException('Accepted invalid input');}catch(InvalidArgumentException $e){}}
$now=time();$base=['tenant_id'=>'1','quota_day'=>gmdate('Y-m-d'),'quota_used'=>100];$calls=[];
MonitorRunner::run([$base+['account_id'=>'1','daily_request_limit'=>90],$base+['account_id'=>'2','daily_request_limit'=>20000],$base+['account_id'=>'3','daily_request_limit'=>20000,'rate_limited_until'=>$now+600]],function($t,$id)use(&$calls){$calls[]=$id;},fn()=>null,90,$now);
check($calls===['2'],'Monitor respects account override and upstream block');
$health=ProviderHealth::describe(['token_box'=>'opaque','rate_limited_until'=>$now+600,'quota_used'=>10,'quota_day'=>gmdate('Y-m-d'),'cache_at'=>$now],20000,$now);check($health['status']==='rate_limited','Upstream rate limit independent of local budget');
echo "Provider sync tests passed\n";
