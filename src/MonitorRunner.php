<?php

declare(strict_types=1);

namespace Climate;

/** Isolate provider failures and report only explicitly safe diagnostic details. */
final class MonitorRunner
{
    public const RETRY_SECONDS = 300;

    public static function reason(\Throwable $error): string
    {
        $message = $error->getMessage();
        if ($error instanceof \DomainException && (in_array($message, [
            'Tado network request failed', 'Tado returned an invalid response',
            'Tado token renewal failed; reconnect if necessary', 'Tado token response incomplete',
            'Connect a Tado account first', 'Tado account busy', 'Tado provider disabled',
            'Local daily request budget exhausted',
            'Tado request limit reached; cloud requests paused until the next UTC day',
            'Tado returned incomplete home inventory', 'Tado returned an invalid home identifier',
            'Tado returned incomplete room or device inventory', 'Tado returned an invalid room',
            'Tado returned no homes; previous inventory retained',
            'Tado returned invalid or duplicate home identifiers; previous inventory retained',
            'Tado returned no zones or devices; previous inventory retained',
            'Tado omitted a previously populated home; previous inventory retained',
            'Tado returned empty zones for a previously populated home; previous inventory retained',
            'Tado returned empty devices for a previously populated home; previous inventory retained',
        ], true) || preg_match('/^Tado API returned HTTP [1-5][0-9]{2}$/D', $message))) {
            return $message;
        }
        return match (true) {
            $error instanceof \PDOException => 'Database operation failed',
            $error instanceof \JsonException => 'Invalid stored or provider JSON',
            $error instanceof \SodiumException => 'Credential decryption failed',
            default => 'Unexpected provider refresh error',
        };
    }

    /** Suppress repeated identical status messages when private state is available. */
    private static function transition(?string $dir, string $key, string $message, callable $log): void
    {
        if ($dir === null) { if ($message !== '') $log($message); return; }
        $path = "$dir/$key.log-state";
        $old = is_file($path) ? (string)@file_get_contents($path) : '';
        if ($old === $message) return;
        if ($message !== '') $log($message);
        @file_put_contents($path,$message,LOCK_EX);
    }

    /** A deferred account is unavailable, not a successful observation. */
    public static function run(iterable $accounts, callable $refresh, callable $log, int $limit, int $now, ?string $stateDir = null): int
    {
        $ok = $failed = $deferred = 0;
        foreach ($accounts as $account) {
            $tenant = (string)$account['tenant_id'];
            $id = (string)$account['account_id'];
            $label = "tenant $tenant account $id";
            if (!ctype_digit($tenant) || !ctype_digit($id)) {
                $log('ERROR: Invalid monitoring account identifier');
                $failed++;
                continue;
            }
            $file = $stateDir === null ? null : "$stateDir/$tenant-$id.retry";
            if ((int)($account['rate_limited_until']??0)>$now || (($account['quota_day'] ?? null) === gmdate('Y-m-d', $now) && (int)($account['quota_used'] ?? 0) >= (int)($account['daily_request_limit']??$limit))) {
                self::transition($stateDir,"$tenant-$id","WARNING: Monitoring deferred for $label: daily request budget exhausted",$log);
                $deferred++;
                continue;
            }
            if ($file !== null && is_file($file) && (int)@file_get_contents($file) > $now) {
                $deferred++;
                continue;
            }
            try {
                $refresh($tenant, $id);
                $ok++;
                self::transition($stateDir,"$tenant-$id",'',$log);
                if ($file !== null && is_file($file) && !@unlink($file)) $log("WARNING: Cannot clear retry state for $label");
            } catch (\Throwable $error) {
                if ($error instanceof ProviderDisabled) continue; // Paused after account selection.
                $failed++;
                self::transition($stateDir,"$tenant-$id","ERROR: Monitoring refresh failed for $label: " . self::reason($error),$log);
                if ($file !== null && @file_put_contents($file, (string)($now + self::RETRY_SECONDS), LOCK_EX) === false) {
                    $log("WARNING: Cannot save retry state for $label");
                }
            }
        }
        if ($failed || $deferred) {
            $status = $ok ? 'partial' : 'unavailable';
            self::transition($stateDir,'summary',"Monitoring $status: successful=$ok failed=$failed deferred=$deferred",$log);
        }
        else self::transition($stateDir,'summary','',$log);
        // Healthy accounts remain usable; all unavailable accounts remain visible as a failure.
        return !$ok && ($failed || $deferred) ? 1 : 0;
    }
}
