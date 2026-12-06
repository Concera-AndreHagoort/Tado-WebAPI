<?php
declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

/** Optional local HAP transport, restricted to authorized provider accounts. */
final class Hap
{
    public static function call(string $tenant, string $account, array $body): array
    {
        $path = Environment::hapSocket();
        $socket = @stream_socket_client('unix://' . $path, $errno, $error, 2);
        if (!$socket) {
            if ($errno === 13) throw new \DomainException('Local HAP communication failed: socket permission denied.');
            if ($errno === 2) throw new \DomainException('Local HAP socket is missing. The service may be stopped or not installed.');
            if ($errno === 111) throw new \DomainException('Local HAP socket refused the connection. The service may be stopped.');
            throw new \DomainException('Local HAP communication failed. Check the service and socket.');
        }
        try {
            stream_set_timeout($socket, 55);
            $body['scope'] = $tenant . '-' . $account;
            $message = json_encode($body, JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($socket, $message) !== strlen($message)) throw new \DomainException('HAP communication failed');
            $line = fgets($socket, 8388608);
            if ($line === false) throw new \DomainException('HAP response timed out');
            $result = json_decode($line,true,32,JSON_THROW_ON_ERROR);
            if (isset($result['error'])) throw new \DomainException($result['error']);
            if (!is_array($result['data'] ?? null)) throw new \DomainException('Invalid HAP response');
            return $result['data'];
        } finally { fclose($socket); }
    }
}
