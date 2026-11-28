<?php

declare(strict_types=1);

require __DIR__ . '/../src/Core.php';

$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--status', '--dry-run', '--upgrade'], true)) {
    fwrite(STDERR, "Invalid migration mode.\n");
    exit(2);
}

$stage = 'database connection';
try {
    $db = Climate\Core::db();
    $stage = 'schema inspection';
    $expected = ['audit_events'=>'id,tenant_id,home_id,entity_scope,entity_id,observed_at,event_at,action,outcome,origin,actor_id,api_key_id,ip_address,command_id,tolerance_id,confidence,evidence,before_json,after_json','audit_zone_baselines'=>'tenant_id,home_id,zone_id,observed_at,settings_json','audit_event_devices'=>'event_id,device_id', 'control_commands' => 'id,tenant_id,user_id,zone_id,requested_at,command_json,status', 'browser_sessions' => 'token_hash,api_key_id,expires_at,last_seen', 'user_preferences' => 'user_id,interface_mode', 'performance_tolerances' => 'tenant_id,scope,home_id,entity_id,lower_tolerance,upper_tolerance', 'performance_tolerance_audit' => 'id,tenant_id,user_id,changed_at,change_json', 'monitoring_samples' => 'tenant_id,observed_at,inventory_json', 'tenants' => 'id,name', 'users' => 'id,tenant_id,email,password_hash,role', 'zones' => 'id,tenant_id,name,provider,temperature,target_temperature,mode,updated_at', 'api_keys' => 'id,user_id,token_hash', 'tado_accounts' => 'tenant_id,token_box,expires_at,pending_box,pending_until,next_poll,poll_interval,cache_json,cache_at,quota_day,quota_used'];
    $auditTables = ['audit_events', 'audit_zone_baselines', 'audit_event_devices'];
    $missingAudit = [];
    foreach ($expected as $table => $columns) {
        $stage = 'checking ' . $table;
        try {
            $actual = $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1146 && in_array($table, $auditTables, true)) {
                $missingAudit[] = $table;
                echo "$table: missing (migration 008)\n";
                continue;
            }
            throw $e;
        }
        $missing = array_diff(explode(',', $columns), $actual);
        if ($missing) {
            throw new RuntimeException('Missing columns in ' . $table . ': ' . implode(', ', $missing));
        }
        echo "$table: required columns present\n";
    }

    if ($missingAudit && $mode === '--upgrade') {
        $stage = 'applying migration 008';
        $sql = file_get_contents(__DIR__ . '/../migrations/008.sql');
        if ($sql === false) {
            throw new RuntimeException('Cannot read migrations/008.sql');
        }
        // Migration 008 contains only three CREATE TABLE statements, with no embedded semicolons.
        foreach (explode(';', $sql) as $statement) {
            if (trim($statement) !== '') {
                $db->exec($statement);
            }
        }
        foreach ($auditTables as $table) {
            $stage = 'verifying ' . $table;
            $actual = $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff(explode(',', $expected[$table]), $actual)) {
                throw new RuntimeException('Missing required columns in ' . $table);
            }
        }
        echo "Migration 008 applied; required schema present for 0.4.5-dev.\n";
    } elseif ($missingAudit) {
        echo "Migration 008 required. Run ./migrate.sh --upgrade after backing up the database. No data modified.\n";
        exit($mode === '--dry-run' || $mode === '--status' ? 0 : 1);
    } else {
        echo "Required schema present for 0.4.5-dev. No data modified.\n";
    }
} catch (Throwable $e) {
    // Connection errors can contain configuration details. Never print credentials.
    $detail = $e instanceof PDOException
        ? ($stage === 'database connection' ? 'SQLSTATE ' . $e->getCode() . ' (driver code ' . ($e->errorInfo[1] ?? 'unknown') . ')' : $e->getMessage())
        : ($stage === 'database connection' ? 'Unable to load configuration or initialize database connection.' : $e->getMessage());
    fwrite(STDERR, "Schema operation failed ($stage): $detail\n");
    if ($mode === '--upgrade') {
        fwrite(STDERR, "Do not activate the release. MySQL DDL is not transactional; migration 008 can be retried after resolving the error.\n");
    }
    exit(1);
}
