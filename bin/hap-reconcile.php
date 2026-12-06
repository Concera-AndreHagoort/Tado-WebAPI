<?php
require_once __DIR__.'/../src/Core.php';
require_once __DIR__.'/../src/Accounts.php';
require_once __DIR__.'/../src/Hap.php';
require_once __DIR__.'/../src/HapProviders.php';
try {
    $db=Climate\Core::db();
    foreach ($db->query('SELECT id FROM tenants')->fetchAll(PDO::FETCH_COLUMN) as $tenant) {
        $result=Climate\HapProviders::reconcile($db,(string)$tenant);
        echo 'HAP associations moved: '.$result['moved']."\n";
    }
} catch (Throwable $e) { fwrite(STDERR,"HAP association reconciliation failed; retry after checking service availability.\n"); exit(1); }
