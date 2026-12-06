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
    $expected += ['provider_accounts'=>'tenant_id,account_id,name,token_box,expires_at,pending_box,pending_until,next_poll,poll_interval,cache_json,cache_at,quota_day,quota_used','user_hidden_homes'=>'user_id,home_id','monitoring_home_samples'=>'tenant_id,home_id,observed_at,inventory_json','audit_device_baselines'=>'tenant_id,home_id,device_id,observed_at,state_json','audit_event_zones'=>'event_id,zone_id'];
    $newTables=['provider_accounts','user_hidden_homes','monitoring_home_samples','audit_device_baselines','audit_event_zones'];
    $inspect = static function () use ($db,$expected,$newTables): array {
        $missing=[];
        foreach ($expected as $table=>$columns) {
            try { $actual=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN); }
            catch (PDOException $e) {
                if ((int)($e->errorInfo[1]??0)===1146 && in_array($table,$newTables,true)) {
                    echo "$table: missing (migration 009)\n"; $missing[]=$table; continue;
                }
                throw $e;
            }
            if ($diff=array_diff(explode(',',$columns),$actual)) throw new RuntimeException('Missing columns in '.$table.': '.implode(', ',$diff));
            echo "$table: required columns present\n";
        }
        if (!$missing && $db->query('SELECT COUNT(*) FROM tado_accounts t WHERE NOT EXISTS (SELECT 1 FROM provider_accounts p WHERE p.tenant_id=t.tenant_id AND p.account_id=1)')->fetchColumn()) $missing[]='legacy account import';
        if (!$missing && $db->query('SELECT COUNT(*) FROM control_commands c WHERE NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.tenant_id=c.tenant_id AND a.command_id=c.id)')->fetchColumn()) $missing[]='legacy command audit import';
        if (!$missing && $db->query('SELECT COUNT(*) FROM performance_tolerance_audit t WHERE NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.tenant_id=t.tenant_id AND a.tolerance_id=t.id)')->fetchColumn()) $missing[]='legacy tolerance audit import';
        return $missing;
    };
    $missing=$inspect();
    if ($missing && $mode==='--upgrade') {
        $stage='applying migration 009';
        foreach (explode(';',file_get_contents(__DIR__.'/../migrations/009.sql')) as $statement) if (trim($statement)!=='') $db->exec($statement);
        $stage='verifying migration 009';
        if ($inspect()) throw new RuntimeException('Migration 009 incomplete');
        echo "Migration 009 applied.\n";
    } elseif ($missing) {
        echo "Migration 009 required: ".implode(', ',$missing).". Back up and quiesce old release before upgrading.\n";
        exit(in_array($mode,['--dry-run','--status'],true)?0:1);
    }
    $stage='inspecting migration 010';
    $columns=$db->query('SHOW COLUMNS FROM provider_accounts')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('enabled',$columns,true)) {
        if ($mode!=='--upgrade') {
            echo "Migration 010 required: provider_accounts.enabled. Back up and quiesce old release before upgrading.\n";
            exit(in_array($mode,['--dry-run','--status'],true)?0:1);
        }
        $stage='applying migration 010';
        $db->exec(file_get_contents(__DIR__.'/../migrations/010.sql'));
        echo "Migration 010 applied.\n";
    }
    $stage='verifying migration 010';
    $enabled=$db->query("SHOW COLUMNS FROM provider_accounts LIKE 'enabled'")->fetch(PDO::FETCH_ASSOC);
    if (!$enabled || $enabled['Null']!=='NO' || (string)$enabled['Default']!=='1' || !preg_match('/^tinyint(?:\(1\))?$/i',$enabled['Type'])) throw new RuntimeException('Invalid provider_accounts.enabled schema');
    $stage='inspecting migration 011';
    $columns=$db->query('SHOW COLUMNS FROM provider_accounts')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('connection_type',$columns,true) && !in_array('hap_bridge_id',$columns,true)) {
        if ($mode!=='--upgrade') {
            echo "Migration 011 required: provider_accounts.connection_type. Back up and quiesce old release before upgrading.\n";
            exit(in_array($mode,['--dry-run','--status'],true)?0:1);
        }
        $db->exec(file_get_contents(__DIR__.'/../migrations/011.sql'));
        echo "Migration 011 applied.\n";
    }
    $columns=$db->query('SHOW COLUMNS FROM provider_accounts')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('connection_type',$columns,true) || !in_array('hap_bridge_id',$columns,true)) throw new RuntimeException('Incomplete migration 011');
    $indexes=$db->query('SHOW INDEX FROM provider_accounts')->fetchAll(PDO::FETCH_ASSOC);
    $unique=array_values(array_filter($indexes,static fn($i)=>$i['Key_name']==='uq_tenant_hap_bridge' && !(int)$i['Non_unique']));
    if (count($unique)!==2) throw new RuntimeException('Missing unique HAP bridge index');
    $stage='inspecting migration 012';
    $tables=['zone_prediction_settings'=>'tenant_id,zone_id,settings_json','zone_demand_samples'=>'tenant_id,zone_id,observed_at,power_demand','zone_forecast_history'=>'tenant_id,zone_id,bucket,calculated_at,forecast_json'];
    $missing=[];
    foreach ($tables as $table=>$cols) {
        try { $actual=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN); }
        catch (PDOException $e) { if ((int)($e->errorInfo[1]??0)!==1146) throw $e; $missing[]=$table; continue; }
        if (array_diff(explode(',',$cols),$actual)) throw new RuntimeException('Invalid '.$table.' schema');
    }
    if ($missing) {
        if ($mode!=='--upgrade') { echo "Migration 012 required: zone prediction tables. Back up and quiesce old release before upgrading.\n"; exit(in_array($mode,['--dry-run','--status'],true)?0:1); }
        foreach (explode(';',file_get_contents(__DIR__.'/../migrations/012.sql')) as $sql) if (trim($sql)!=='') $db->exec($sql);
        echo "Migration 012 applied.\n";
    }
    $stage='inspecting migration 013';
    $tables=['user_account_state'=>'user_id,enabled','account_sessions'=>'token_hash,user_id,expires_at,last_seen','account_login_limits'=>'scope_hash,window_at,attempts','passkey_user_handles'=>'user_id,user_handle','user_passkeys'=>'credential_hash,credential_id,user_id,rp_id,public_key,signature_counter,name,created_at,last_used_at','passkey_challenges'=>'token_hash,challenge,purpose,user_id,session_hash,credential_version,origin,name,expires_at'];
    $inspect013=static function()use($db,$tables):array{
        $missing=[];
        foreach($tables as $table=>$cols){
            try{$actual=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);}
            catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;$missing[]=$table;continue;}
            if(array_diff(explode(',',$cols),$actual))throw new RuntimeException('Invalid '.$table.' schema');
        }
        return $missing;
    };
    if($inspect013()){
        if($mode!=='--upgrade'){echo "Migration 013 required: user account tables. Back up and quiesce old release before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 013';
        foreach(explode(';',file_get_contents(__DIR__.'/../migrations/013.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
        if($inspect013())throw new RuntimeException('Incomplete migration 013');
        echo "Migration 013 applied.\n";
    }
    $stage='inspecting migration 014';
    $tables014=['measurement_channels'=>'id,tenant_id,provider,device_key,component_key,name,quantity,max_age_seconds,zone_id,measurement_role,priority,latest_value,observed_at,received_at','measurement_samples'=>'channel_id,observed_at,value,received_at'];
    $inspect014=static function()use($db,$tables014):array{
        $missing=[];
        foreach($tables014 as $table=>$cols){
            try{$actual=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);}
            catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;$missing[]=$table;continue;}
            if(array_diff(explode(',',$cols),$actual))throw new RuntimeException('Invalid '.$table.' schema');
        }
        return $missing;
    };
    if($inspect014()){
        if($mode!=='--upgrade'){echo "Migration 014 required: measurement channel tables. Back up and quiesce old release before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 014';
        foreach(explode(';',file_get_contents(__DIR__.'/../migrations/014.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
        if($inspect014())throw new RuntimeException('Incomplete migration 014');
        echo "Migration 014 applied.\n";
    }
    $stage='inspecting migration 015';
    $tables015=['climate_topology'=>'tenant_id,revision,topology_json'];
    $inspect015=static function()use($db,$tables015):array{
        $missing=[];
        foreach($tables015 as $table=>$cols){
            try{$actual=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);}
            catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;$missing[]=$table;continue;}
            if(array_diff(explode(',',$cols),$actual))throw new RuntimeException('Invalid '.$table.' schema');
        }
        return $missing;
    };
    if($inspect015()){
        if($mode!=='--upgrade'){echo "Migration 015 required: independent topology table. Back up and quiesce old release before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 015';
        foreach(explode(';',file_get_contents(__DIR__.'/../migrations/015.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
        if($inspect015())throw new RuntimeException('Incomplete migration 015');
        echo "Migration 015 applied.\n";
    }
    $stage='inspecting migration 016';
    $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='provider_sync_settings'")->fetchColumn();
    if(!$exists){
        if($mode!=='--upgrade'){echo "Migration 016 required: per-provider synchronization settings. Back up before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 016';$db->exec(file_get_contents(__DIR__.'/../migrations/016.sql'));
        echo "Migration 016 applied.\n";
    }
    $columns=$db->query('SHOW COLUMNS FROM provider_sync_settings')->fetchAll(PDO::FETCH_COLUMN);
    if(array_diff(['tenant_id','account_id','daily_request_limit','minimum_refresh_interval','rate_limited_until'],$columns))throw new RuntimeException('Invalid provider_sync_settings schema');
    $stage='inspecting migration 017';
    $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='local_provider_settings'")->fetchColumn();
    if(!$exists){
        if($mode!=='--upgrade'){echo "Migration 017 required: local providers. Back up before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 017';$db->exec(file_get_contents(__DIR__.'/../migrations/017.sql'));echo "Migration 017 applied.\n";
    }
    $columns=$db->query('SHOW COLUMNS FROM local_provider_settings')->fetchAll(PDO::FETCH_COLUMN);
    if(array_diff(['tenant_id','account_id','kind','host','port','device_key','model','credential_box','interval_seconds','last_attempt','last_success','last_error'],$columns))throw new RuntimeException('Invalid local provider schema');
    $stage='inspecting migration 018';
    $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hap_connection_settings'")->fetchColumn();
    if(!$exists){
        if($mode!=='--upgrade'){echo "Migration 018 required: HAP connection associations. Back up before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 018';$db->exec(file_get_contents(__DIR__.'/../migrations/018.sql'));
        $db->exec("INSERT IGNORE INTO hap_connection_settings(tenant_id,account_id,bridge_id,legacy_candidate) SELECT tenant_id,account_id,hap_bridge_id,1 FROM provider_accounts WHERE connection_type='hap' AND hap_bridge_id IS NOT NULL");
        echo "Migration 018 applied.\n";
    }
    $columns=$db->query('SHOW COLUMNS FROM hap_connection_settings')->fetchAll(PDO::FETCH_COLUMN);
    if(array_diff(['tenant_id','account_id','bridge_id','cloud_account_id','cloud_bridge_serial','legacy_candidate'],$columns))throw new RuntimeException('Invalid HAP connection schema');
    $stage='inspecting migration 019';
    $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='provider_raw_snapshots'")->fetchColumn();
    if(!$exists){
        if($mode!=='--upgrade'){echo "Migration 019 required: provider raw snapshots. Back up before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 019';$db->exec(file_get_contents(__DIR__.'/../migrations/019.sql'));echo "Migration 019 applied.\n";
    }
    $columns=array_column($db->query('SHOW COLUMNS FROM provider_raw_snapshots')->fetchAll(PDO::FETCH_ASSOC),'Field');
    if(array_diff(['tenant_id','account_id','observed_at','payload','forecasts_json'],$columns))throw new RuntimeException('Invalid provider raw snapshot schema');
    $stage='inspecting migration 020';
    $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='device_tile_preferences'")->fetchColumn();
    if(!$exists){
        if($mode!=='--upgrade'){echo "Migration 020 required: device tile preferences. Back up before upgrading.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 020';$db->exec(file_get_contents(__DIR__.'/../migrations/020.sql'));echo "Migration 020 applied.\n";
    }
    $columns=$db->query('SHOW COLUMNS FROM device_tile_preferences')->fetchAll(PDO::FETCH_COLUMN);
    if(array_diff(['tenant_id','device_key','measurement_keys'],$columns))throw new RuntimeException('Invalid device tile preferences schema');
    $stage='inspecting local provider failure count (020)';
    $columns=$db->query('SHOW COLUMNS FROM local_provider_settings')->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('consecutive_failures',$columns,true)){
        if($mode!=='--upgrade'){echo "Migration 020 required: local provider failure count.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $db->exec('ALTER TABLE local_provider_settings ADD COLUMN consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0');
    }
    $stage='inspecting migration 021';
    $tables021=['room_control_settings'=>['tenant_id','room_id','revision','settings_json','sync_json'],'room_control_samples'=>['tenant_id','room_id','observed_at','sample_json']];
    $inspect021=static function()use($db,$tables021):array{
        $missing=[];
        foreach($tables021 as $table=>$expected){
            try{$columns=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);}
            catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;$missing[]=$table;continue;}
            if(array_diff($expected,$columns))throw new RuntimeException('Invalid '.$table.' schema');
        }return $missing;
    };
    if($inspect021()){
        if($mode!=='--upgrade'){echo "Migration 021 required: physical room control and history.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        foreach(explode(';',file_get_contents(__DIR__.'/../migrations/021.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
        if($inspect021())throw new RuntimeException('Incomplete migration 021');
        echo "Migration 021 applied.\n";
    }
    $stage='inspecting migration 022';
    $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='device_climate_samples'")->fetchColumn();
    if(!$exists){
        if($mode!=='--upgrade'){echo "Migration 022 required: device climate history.\n";exit(in_array($mode,['--dry-run','--status'],true)?0:1);}
        $stage='applying migration 022';$db->exec(file_get_contents(__DIR__.'/../migrations/022.sql'));echo "Migration 022 applied.\n";
    }
    $columns=$db->query('SHOW COLUMNS FROM device_climate_samples')->fetchAll(PDO::FETCH_COLUMN);
    if(array_diff(['tenant_id','device_key','observed_at','sample_json'],$columns))throw new RuntimeException('Invalid device climate history schema');
    echo "Required schema present for 0.5.54-dev." . ($mode==='--upgrade'?'':' No data modified.') . "\n";
} catch (Throwable $e) {
    // Connection errors can contain configuration details. Never print credentials.
    $detail = $e instanceof PDOException
        ? ($stage === 'database connection' ? 'SQLSTATE ' . $e->getCode() . ' (driver code ' . ($e->errorInfo[1] ?? 'unknown') . ')' : $e->getMessage())
        : ($stage === 'database connection' ? 'Unable to load configuration or initialize database connection.' : $e->getMessage());
    fwrite(STDERR, "Schema operation failed ($stage): $detail\n");
    if ($mode === '--upgrade') {
        fwrite(STDERR, "Do not activate the release. MySQL DDL is not transactional; the migration can be retried after inspecting the schema and resolving the error.\n");
    }
    exit(1);
}
