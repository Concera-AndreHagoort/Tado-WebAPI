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
foreach ($db->query('SELECT tenant_id FROM tado_accounts WHERE token_box IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $tenant) {
    try {
        (new Tado($db, (string) $tenant))->run('refresh');
    } catch (Throwable $error) {
        fwrite(STDERR, "Monitoring refresh failed for tenant $tenant\n");
        $failed = true;
    }
}
exit($failed ? 1 : 0);
