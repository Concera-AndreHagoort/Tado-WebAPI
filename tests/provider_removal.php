<?php
declare(strict_types=1);
require __DIR__.'/../src/Accounts.php';
use Climate\Accounts;
$now=1000;
$base=['account_id'=>3,'connection_type'=>'cloud','hap_bridge_id'=>null,'token_box'=>null,'pending_box'=>null,'pending_until'=>0,'cache_json'=>null];
foreach ([
    [[],true],
    [['cache_json'=>'[]'],true],
    [['cache_json'=>'[{"id":2}]'],true],
    [['pending_box'=>'expired','pending_until'=>999],true],
    [['pending_box'=>'expired','pending_until'=>1000],true],
    [['pending_box'=>'active','pending_until'=>1001],false],
    [['token_box'=>'stored','expires_at'=>0],false],
    [['token_box'=>'0'],false],
    [['account_id'=>1],false],
    [['connection_type'=>'hap'],false],
    [['hap_bridge_id'=>'aa:bb:cc:dd:ee:ff'],false],
    [['enabled'=>0,'token_box'=>'stored'],false],
] as [$overrides,$allowed]) {
    if ((Accounts::removalBlocker($overrides+$base,$now)===null)!==$allowed) throw new RuntimeException('Removal policy failed: '.json_encode($overrides));
}
echo "Provider removal policy: 12 cases passed\n";
