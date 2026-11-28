<?php

declare(strict_types=1);

require __DIR__ . '/../src/Core.php';
try {
    $db = Climate\Core::db();
    $expected = ['control_commands' => 'id,tenant_id,user_id,zone_id,requested_at,command_json,status', 'browser_sessions' => 'token_hash,api_key_id,expires_at,last_seen', 'user_preferences' => 'user_id,interface_mode', 'performance_tolerances' => 'tenant_id,scope,home_id,entity_id,lower_tolerance,upper_tolerance', 'performance_tolerance_audit' => 'id,tenant_id,user_id,changed_at,change_json', 'monitoring_samples' => 'tenant_id,observed_at,inventory_json', 'tenants' => 'id,name', 'users' => 'id,tenant_id,email,password_hash,role', 'zones' => 'id,tenant_id,name,provider,temperature,target_temperature,mode,updated_at', 'api_keys' => 'id,user_id,token_hash', 'tado_accounts' => 'tenant_id,token_box,expires_at,pending_box,pending_until,next_poll,poll_interval,cache_json,cache_at,quota_day,quota_used'];
    foreach ($expected as $table => $columns) {
        $actual = $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff(explode(',', $columns), $actual)) {
            throw new RuntimeException('Missing columns in ' . $table);
        }
        echo"$table: required columns present\n";
    }
    echo"Required schema present for 0.4.0-dev. No data modified.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Schema check failed; verify database configuration and existing migrations.\n");
    exit(1);
}
