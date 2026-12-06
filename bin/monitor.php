<?php

declare(strict_types=1);

use Climate\Core;
use Climate\MonitorRunner;
use Climate\Tado;

foreach (['Core', 'ProviderConfig', 'Tado', 'Inventory', 'Monitoring', 'MonitorRunner', 'Audit', 'LocalProviders'] as $class) {
    require_once __DIR__ . '/../src/' . $class . '.php';
}
$log = static fn(string $message) => fwrite(STDERR, $message . "\n");
try {
    $db = Core::db();
    $config = Climate\ProviderConfig::load(require Climate\Environment::configFile());
    $localResult=Climate\LocalProviders::monitor($db,$log);
    if (!$config['enabled']) exit($localResult);
    $stateDir = Climate\Environment::monitorState();
    $stateDir = $stateDir && is_dir($stateDir) && is_writable($stateDir) ? $stateDir : null;
    if($stateDir!==null)file_put_contents($stateDir.'/cloud-monitor-heartbeat',(string)time(),LOCK_EX);
    $accounts = $db->query('SELECT a.tenant_id,a.account_id,a.quota_day,a.quota_used,s.daily_request_limit,s.rate_limited_until FROM provider_accounts a LEFT JOIN provider_sync_settings s USING(tenant_id,account_id) WHERE a.enabled=1 AND a.token_box IS NOT NULL ORDER BY a.tenant_id,a.account_id')->fetchAll(PDO::FETCH_ASSOC);
    $refresh = static function(string $tenant, string $id) use ($db) {
        try { return (new Tado($db,$tenant,$id))->run('refresh'); }
        catch (Throwable $error) {
            // Also report failures before the provider lock or constructor completes.
            if (!($error instanceof Climate\ProviderDisabled) && $error->getMessage() !== 'Local daily request budget exhausted') Climate\ProviderHealth::record($tenant,$id,MonitorRunner::reason($error));
            throw $error;
        }
    };
    exit(max($localResult,MonitorRunner::run($accounts, $refresh, $log, $config['daily_request_limit'], time(), $stateDir)));
} catch (Throwable $error) {
    $log('ERROR: Monitoring initialization failed: ' . MonitorRunner::reason($error));
    exit(1);
}
