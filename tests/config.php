<?php

require __DIR__ . '/../src/ProviderConfig.php';
use Climate\ProviderConfig;
$c = ProviderConfig::load([]);
if ($c['minimum_refresh_interval'] !== 60 || $c['daily_request_limit'] !== 90) {
    exit(1);
}
$c = ProviderConfig::load(['providers' => ['tado_gen1' => ['minimum_refresh_interval' => 120, 'allow_force_discovery' => false]]]);
if ($c['minimum_refresh_interval'] !== 120 || $c['allow_force_discovery'] !== false) {
    exit(1);
}
try {
    ProviderConfig::load(['providers' => ['tado_gen1' => ['minimum_refresh_interval' => 0]]]);
    exit(1);
} catch (InvalidArgumentException $e) {
}
echo"Provider configuration tests passed\n";
