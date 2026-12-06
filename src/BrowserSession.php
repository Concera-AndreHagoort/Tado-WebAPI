<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

/** Server-side browser sessions; only hashes of random credentials are stored. */
final class BrowserSession
{
    public const COOKIE = '__Host-climate_session'; // Legacy name; runtime code uses cookieName().

    public static function cookieName(): string { return Environment::cookieName('session'); }

    /** Read bounded session lifetimes from the existing external configuration. */
    public static function limits(array $config): array
    {
        $absolute = (int) ($config['browser_session']['lifetime_seconds'] ?? 2592000);
        $idle = (int) ($config['browser_session']['idle_seconds'] ?? 604800);
        if ($absolute < 60 || $absolute > 31536000 || $idle < 60 || $idle > $absolute) {
            throw new \InvalidArgumentException('Invalid browser session lifetime');
        }
        return [$absolute, $idle];
    }

    /** Require a same-origin browser request for cookie-authenticated mutations. */
    public static function sameOrigin(array $server): bool
    {
        return ($server['HTTPS'] ?? '') === 'on'
            && ($server['HTTP_ORIGIN'] ?? '') === 'https://' . ($server['HTTP_HOST'] ?? '')
            && ($server['HTTP_X_CLIMATE_CSRF'] ?? '') === '1';
    }

    /** Missing preference preserves compatibility with existing login clients. */
    public static function remember(array $body): bool
    {
        if (!array_key_exists('remember', $body)) return true;
        if (!is_bool($body['remember'])) throw new \InvalidArgumentException('Invalid remember preference');
        return $body['remember'];
    }

    /** A non-persistent cookie still has server-side absolute and idle expiry. */
    public static function cookieExpiry(int $expires, bool $remember): int
    {
        return $remember ? $expires : 0;
    }

    /** Set or clear a host-only, HTTPS-only cookie inaccessible to JavaScript. */
    public static function cookie(string $token, int $expires): void
    {
        setcookie(self::cookieName(), $token, ['expires' => $expires, 'path' => Environment::cookiePath(),
            'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    }

    /** Revoke the supplied browser credential, if present. */
    public static function revoke(\PDO $db, string $token): void
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token)) {
            $hash=hash('sha256', $token);
            $db->prepare('DELETE FROM browser_sessions WHERE token_hash=?')->execute([$hash]);
            $db->prepare('DELETE FROM account_sessions WHERE token_hash=?')->execute([$hash]);
        }
    }
}
