<?php

declare(strict_types=1);

use Climate\Core;
use Climate\MonitorRunner;
use Climate\Tado;

foreach (['Core', 'ProviderConfig', 'Tado', 'Inventory', 'Monitoring', 'MonitorRunner', 'Audit', 'LocalProviders', 'Rooms', 'DeviceHistory'] as $class) {
    require_once __DIR__ . '/../src/' . $class . '.php';
}
$log = static fn(string $message) => fwrite(STDERR, $message . "\n");
try {
    $db = Core::db();
    $config = Climate\ProviderConfig::load(require Climate\Environment::configFile());
    $localResult=Climate\LocalProviders::monitor($db,$log);
    $recordRooms=static function()use($db,$log):int{
        $failed=0;foreach($db->query('SELECT DISTINCT tenant_id FROM room_control_settings')->fetchAll(PDO::FETCH_COLUMN) as $tenant){try{Climate\Rooms::record($db,(string)$tenant,time());}catch(Throwable $e){$failed=1;$log('ERROR: Room monitoring failed for tenant '.(string)$tenant.': '.MonitorRunner::reason($e));}}foreach($db->query('SELECT DISTINCT tenant_id FROM provider_accounts')->fetchAll(PDO::FETCH_COLUMN) as $tenant){try{Climate\DeviceHistory::record($db,(string)$tenant,time());}catch(Throwable $e){$failed=1;$log('ERROR: Device climate monitoring failed for tenant '.(string)$tenant.': '.MonitorRunner::reason($e));}}return $failed;
    };
    if (!$config['enabled']) exit(max($localResult,$recordRooms()));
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
    $cloudResult=MonitorRunner::run($accounts, $refresh, $log, $config['daily_request_limit'], time(), $stateDir);
    exit(max($localResult,$cloudResult,$recordRooms()));
} catch (Throwable $error) {
    $log('ERROR: Monitoring initialization failed: ' . MonitorRunner::reason($error));
    exit(1);
}
