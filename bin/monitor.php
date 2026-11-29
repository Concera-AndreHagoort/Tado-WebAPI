<?php

declare(strict_types=1);

use Climate\Core;
use Climate\MonitorRunner;
use Climate\Tado;

foreach (['Core', 'ProviderConfig', 'Tado', 'Inventory', 'Monitoring', 'MonitorRunner'] as $class) {
    require_once __DIR__ . '/../src/' . $class . '.php';
}
$log = static fn(string $message) => fwrite(STDERR, $message . "\n");
try {
    $db = Core::db();
    $config = Climate\ProviderConfig::load(require getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php');
    if (!$config['enabled']) exit(0);
    $stateDir = getenv('STATE_DIRECTORY');
    $stateDir = $stateDir && is_dir($stateDir) && is_writable($stateDir) ? $stateDir : null;
    $accounts = $db->query('SELECT tenant_id,account_id,quota_day,quota_used FROM provider_accounts WHERE enabled=1 AND token_box IS NOT NULL ORDER BY tenant_id,account_id')->fetchAll(PDO::FETCH_ASSOC);
    $refresh = static function(string $tenant, string $id) use ($db) {
        try { return (new Tado($db,$tenant,$id))->run('refresh'); }
        catch (Throwable $error) {
            // Also report failures before the provider lock or constructor completes.
            if (!($error instanceof Climate\ProviderDisabled) && $error->getMessage() !== 'Local daily request budget exhausted') Climate\ProviderHealth::record($tenant,$id,MonitorRunner::reason($error));
            throw $error;
        }
    };
    exit(MonitorRunner::run($accounts, $refresh, $log, $config['daily_request_limit'], time(), $stateDir));
} catch (Throwable $error) {
    $log('ERROR: Monitoring initialization failed: ' . MonitorRunner::reason($error));
    exit(1);
}
