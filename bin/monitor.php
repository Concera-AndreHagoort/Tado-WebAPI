<?php

declare(strict_types=1);

use Climate\Core;
use Climate\Inventory;
use Climate\Monitoring;
use Climate\Tado;

foreach (['Core', 'ProviderConfig', 'Tado', 'Inventory', 'Monitoring'] as $class) {
    require __DIR__ . '/../src/' . $class . '.php';
}
$db = Core::db();
$config = require getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php';
if (!Climate\ProviderConfig::load($config)['enabled']) {
    exit(0);
}
$failed = false;
foreach ($db->query('SELECT tenant_id,account_id FROM provider_accounts WHERE token_box IS NOT NULL ORDER BY tenant_id,account_id')->fetchAll(PDO::FETCH_ASSOC) as $account) {
    $tenant=$account['tenant_id'];
    try {
        (new Tado($db, (string) $tenant,(string)$account['account_id']))->run('refresh');
    } catch (Throwable $error) {
        fwrite(STDERR, "Monitoring refresh failed for tenant $tenant account {$account['account_id']}\n");
        $failed = true;
    }
}
exit($failed ? 1 : 0);
