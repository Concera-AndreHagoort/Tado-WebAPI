<?php

declare(strict_types=1);

namespace Climate;

/** Validated Tado provider settings. */
final class ProviderConfig
{

    /**
     * Merge and validate provider configuration.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    public static function load(array $config): array
    {
        $defaults = [
            'enabled' => true,
            'auth_url' => 'https://login.tado.com/oauth2/',
            'api_url' => 'https://my.tado.com/api/v2/',
            'client_id' => '1bb50063-6b0c-4d11-bd99-387f4a91cc46',
            'scope' => 'offline_access',
            'encryption_key_file' => '/etc/climate-gateway/tado.key',
            'connect_timeout' => 8,
            'request_timeout' => 20,
            'minimum_refresh_interval' => 60,
            'token_refresh_margin' => 60,
            'daily_request_limit' => 90,
            'allow_force_discovery' => true,
        ];
        $c = array_replace($defaults, $config['providers']['tado_gen1'] ?? []);
        foreach (['connect_timeout', 'request_timeout', 'minimum_refresh_interval', 'token_refresh_margin', 'daily_request_limit'] as $k) {
            if ((!is_int($c[$k]) || $c[$k] < 1 || $c[$k] > 1000000)) {
                throw new \InvalidArgumentException('Invalid provider setting: ' . $k);
            }
        }
        foreach (['enabled', 'allow_force_discovery'] as $k) {
            if ((!is_bool($c[$k]))) {
                throw new \InvalidArgumentException('Invalid provider setting: ' . $k);
            }
        }
        foreach (['auth_url', 'api_url'] as $k) {
            if ((!is_string($c[$k]) || !filter_var($c[$k], FILTER_VALIDATE_URL) || parse_url($c[$k], PHP_URL_SCHEME) !== 'https' || !str_ends_with($c[$k], '/') || parse_url($c[$k], PHP_URL_USER) !== null || parse_url($c[$k], PHP_URL_QUERY) !== null || parse_url($c[$k], PHP_URL_FRAGMENT) !== null)) {
                throw new \InvalidArgumentException('Invalid HTTPS provider URL');
            }
        }
        foreach (['client_id', 'scope', 'encryption_key_file'] as $k) {
            if ((!is_string($c[$k]) || $c[$k] === '')) {
                throw new \InvalidArgumentException('Invalid provider setting: ' . $k);
            }
        }
        return $c;
    }
}
