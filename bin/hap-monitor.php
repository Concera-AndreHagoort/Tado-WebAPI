<?php

declare(strict_types=1);
require_once __DIR__.'/../src/Core.php';
require_once __DIR__.'/../src/Hap.php';
$log = static fn(string $message) => fwrite(STDERR, $message . "\n");
try {
    $db = Climate\Core::db();
    // Local reads are independent of Cloud authorization and quota.
    if (file_exists('/run/climate-gateway-hap/control.sock')) {
        $localAccounts=$db->query('SELECT tenant_id,account_id FROM provider_accounts WHERE enabled=1 AND connection_type=\'hap\' ORDER BY tenant_id,account_id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($localAccounts as $account) {
            try {
                foreach (Climate\Hap::call((string)$account['tenant_id'],(string)$account['account_id'],['action'=>'list']) as $bridge) {
                    try { Climate\Hap::call((string)$account['tenant_id'],(string)$account['account_id'],['action'=>'read','id'=>$bridge['id']]); }
                    catch (Throwable $e) { $log('HAP read failed for account '.$account['account_id']); }
                }
            } catch (Throwable $e) { $log('HAP list failed for account '.$account['account_id']); }
        }
    }
    exit(0);
} catch (Throwable $e) {
    $log('HAP monitoring initialization failed');
    exit(1);
}
