<?php
require __DIR__ . '/../src/MonitorRunner.php';
use Climate\MonitorRunner;
function check(bool $ok): void { if (!$ok) throw new RuntimeException('Monitor runner assertion failed'); }
$now = 1800000000;
$accounts = [['tenant_id'=>1,'account_id'=>1], ['tenant_id'=>1,'account_id'=>2]];
$logs = $calls = [];
$log = static function($s) use (&$logs) { $logs[]=$s; };
$refresh = static function($t,$a) use (&$calls) { $calls[]=$a; if ($a==='2') throw new DomainException('Tado API returned HTTP 401'); };
$dir = sys_get_temp_dir().'/cg-monitor-'.bin2hex(random_bytes(8)); mkdir($dir,0700);
try {
    check(MonitorRunner::run($accounts,$refresh,$log,90,$now,$dir)===0);
    check($calls===['1','2'] && str_contains(implode(' ',$logs),'HTTP 401') && str_contains(implode(' ',$logs),'partial'));
    $calls=[]; check(MonitorRunner::run($accounts,$refresh,$log,90,$now+60,$dir)===0 && $calls===['1']);
    $calls=[]; check(MonitorRunner::run($accounts,$refresh,$log,90,$now+300,$dir)===0 && $calls===['1','2']);
    check(MonitorRunner::run([$accounts[1]],$refresh,$log,90,$now+301,$dir)===1);
    $calls=[]; $quota=$accounts[0]+['quota_day'=>gmdate('Y-m-d',$now),'quota_used'=>90];
    check(MonitorRunner::run([$quota],$refresh,$log,90,$now)===1 && !$calls);
    check(MonitorRunner::run([$quota],$refresh,$log,90,$now+86400)===0 && $calls===['1']);
    check(MonitorRunner::run([], $refresh,$log,90,$now)===0);
    check(MonitorRunner::reason(new RuntimeException('secret-token'))==='Unexpected provider refresh error');
    check(MonitorRunner::reason(new DomainException('Tado API returned HTTP 401 secret-token'))==='Unexpected provider refresh error');
    check(MonitorRunner::run($accounts,static fn()=>null,$log,90,$now+601,$dir)===0 && !is_file($dir.'/1-2.retry'));
} finally { foreach(glob($dir.'/*') as $f) unlink($f); rmdir($dir); }
echo "Monitor runner tests passed\n";
