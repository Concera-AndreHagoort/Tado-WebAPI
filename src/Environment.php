<?php

declare(strict_types=1);
namespace Climate;

/** Deployment context supplied by the dedicated PHP pool and service units. */
final class Environment
{
    public static function name(): string
    {
        $receipt = self::receiptEnvironment();
        $name = getenv('CLIMATE_ENVIRONMENT');
        if ($name === false || $name === '') {
            if ($receipt !== null) throw new \RuntimeException('CLIMATE_ENVIRONMENT is required for an installed release');
            return 'legacy';
        }
        if (!in_array($name, ['production', 'beta'], true)) throw new \RuntimeException('Invalid deployment environment');
        if ($receipt !== null && $receipt !== $name) throw new \RuntimeException('Runtime environment does not match the installed release');
        if ($receipt !== null) self::configuredFile(true);
        return $name;
    }

    /** Installed releases never inherit the legacy database by a missing CLI variable. */
    public static function configFile(): string
    {
        return self::configuredFile(self::name() !== 'legacy');
    }

    private static function configuredFile(bool $required): string
    {
        $file = getenv('CLIMATE_CONFIG');
        if ($file === false || $file === '') {
            if ($required) throw new \RuntimeException('CLIMATE_CONFIG is required for an explicit deployment environment');
            return '/etc/climate-gateway/config.php';
        }
        if (strlen($file) < 2 || $file[0] !== '/' || str_contains($file, "\0")) throw new \RuntimeException('CLIMATE_CONFIG must be an absolute file path');
        return $file;
    }

    /** The root-owned deployment receipt binds a release tree to one environment. */
    private static function receiptEnvironment(): ?string
    {
        $path = dirname(__DIR__) . '/DEPLOYMENT.json';
        if (!file_exists($path) && !is_link($path)) return null;
        if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 16384) throw new \RuntimeException('Invalid deployment receipt');
        try {
            $receipt = json_decode((string)file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) { throw new \RuntimeException('Invalid deployment receipt'); }
        $environment = is_array($receipt) ? ($receipt['environment'] ?? null) : null;
        if (!in_array($environment, ['production', 'beta'], true)) throw new \RuntimeException('Invalid deployment receipt');
        return $environment;
    }

    public static function basePath(): string
    {
        $base = getenv('CLIMATE_BASE_PATH');
        $expected = self::name() === 'beta' ? '/beta' : '';
        if ($base === false) return $expected;
        if ($base !== $expected) throw new \RuntimeException('Invalid deployment base path');
        return $base;
    }

    /** Match a path boundary exactly; another application's URL is not our API. */
    public static function routePath(?string $path): ?string
    {
        if ($path === null || $path === '' || $path[0] !== '/') return null;
        $base = self::basePath();
        if ($base === '') return $path;
        if ($path === $base) return '/';
        return str_starts_with($path, $base . '/') ? substr($path, strlen($base)) : null;
    }

    public static function cookiePath(): string
    {
        return self::basePath() . '/';
    }

    public static function cookieName(string $purpose): string
    {
        if (!in_array($purpose, ['session', 'passkey'], true)) throw new \InvalidArgumentException('Invalid cookie purpose');
        $name = self::name();
        $prefix = self::cookiePath() === '/' ? '__Host-' : '__Secure-';
        return $prefix . 'climate_' . ($name === 'legacy' ? '' : $name . '_') . $purpose;
    }

    private static function path(string $variable, string $fallback): string
    {
        $value = getenv($variable);
        if ($value === false || $value === '') return $fallback;
        if (strlen($value) < 2 || $value[0] !== '/' || str_contains($value, "\0")) throw new \RuntimeException('Invalid deployment path: ' . $variable);
        return rtrim($value, '/');
    }

    public static function hapState(): string
    {
        $default = self::name() === 'legacy' ? '/var/lib/climate-gateway/hap' : '/var/lib/climate-control/' . self::name() . '/hap';
        return self::path('CLIMATE_HAP_STATE', $default);
    }

    public static function hapSocket(): string
    {
        $default = self::name() === 'legacy' ? '/run/climate-gateway-hap/control.sock' : '/run/climate-control-' . self::name() . '-hap/control.sock';
        return self::path('CLIMATE_HAP_SOCKET', $default);
    }

    public static function monitorState(): string
    {
        $default = self::name() === 'legacy' ? (getenv('STATE_DIRECTORY') ?: '/var/lib/climate-gateway-monitor') : '/var/lib/climate-control/' . self::name() . '/monitor';
        return self::path('CLIMATE_MONITOR_STATE', $default);
    }

    public static function passkeyAutoload(): string
    {
        $default = self::name() === 'legacy' ? '/var/lib/climate-gateway/passkeys/vendor/autoload.php' : '/var/lib/climate-control/' . self::name() . '/passkeys/vendor/autoload.php';
        return self::path('CLIMATE_PASSKEY_AUTOLOAD', $default);
    }

    public static function hapUnitFile(): string
    {
        return '/etc/systemd/system/' . (self::name() === 'legacy' ? 'climate-gateway' : 'climate-control-' . self::name()) . '-hap.service';
    }

    /** MySQL named locks are server-wide, including connections to different databases. */
    public static function lockName(string $tenant): string
    {
        $file = self::configFile();
        $config = is_readable($file) ? require $file : [];
        $dsn = is_array($config) && is_string($config['dsn'] ?? null) ? $config['dsn'] : $file;
        return 'cg-tado-' . substr(hash('sha256', self::name() . "\0" . $dsn . "\0" . $tenant), 0, 48);
    }
}
