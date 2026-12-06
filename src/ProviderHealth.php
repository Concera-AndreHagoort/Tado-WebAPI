<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

/** Optional shared, credential-free diagnostic state; the database remains authoritative for quota and cache. */
final class ProviderHealth
{
    public static function path(string $tenant, string $account): ?string
    {
        $dir = Environment::monitorState();
        return ctype_digit($tenant) && ctype_digit($account) && is_dir($dir) ? "$dir/$tenant-$account.health.json" : null;
    }

    public static function read(string $tenant, string $account): array
    {
        $path = self::path($tenant, $account);
        if (!$path) return [];
        $data=is_readable($path) ? json_decode((string)@file_get_contents($path),true) : [];
        $data=is_array($data) ? $data : [];
        $retry=dirname($path).'/'.$tenant.'-'.$account.'.retry';
        if (is_readable($retry)) $data['retry_at']=(int)@file_get_contents($retry);
        return $data;
    }

    public static function record(string $tenant, string $account, ?string $reason): void
    {
        $path = self::path($tenant, $account);
        if (!$path) return;
        if ($reason === null) { if (is_file($path)) @unlink($path); return; }
        $tmp = @tempnam(dirname($path), '.health-');
        if (!$tmp) return;
        if (@file_put_contents($tmp, json_encode(['reason'=>$reason,'at'=>time()])) !== false) @rename($tmp,$path);
        if (is_file($tmp)) @unlink($tmp);
    }

    public static function describe(array $row, int $limit, int $now, array $failure = [], int $interval = 60): array
    {
        $connected = !empty($row['token_box']);
        $at = (int)($row['cache_at'] ?? 0);
        $reason = is_string($failure['reason'] ?? null) ? $failure['reason'] : '';
        $failedAt = (int)($failure['at'] ?? 0);
        $status = 'operational'; $message = null; $retry = null;
        if (isset($row['enabled']) && !(bool)$row['enabled']) { $status='disabled'; $message='Provider paused. Monitoring and cloud requests are suspended; stored authorization is retained.'; }
        elseif (!$connected) { $status='disconnected'; $message='Provider authorization is not stored.'; }
        elseif ((int)($row['rate_limited_until']??0)>$now) { $status='rate_limited';$message='Provider returned HTTP 429. Cloud requests paused.';$retry=(int)$row['rate_limited_until']; }
        elseif (($row['quota_day'] ?? '') === gmdate('Y-m-d',$now) && (int)($row['quota_used'] ?? 0) >= $limit) {
            $rate = $reason === 'Tado request limit reached; cloud requests paused until the next UTC day' && gmdate('Y-m-d',$failedAt) === gmdate('Y-m-d',$now);
            $status=$rate?'rate_limited':'budget_exhausted';
            $message=$rate?'Provider returned HTTP 429. Cloud requests paused.':'Daily request budget exhausted. Local limit or previous upstream rate limit reached.';
            $retry = (int)(floor($now/86400)+1)*86400;
        } elseif ($reason !== '' && $failedAt >= $at && !in_array($reason,['Local daily request budget exhausted','Tado request limit reached; cloud requests paused until the next UTC day'],true)) {
            $status = in_array($reason,['Tado API returned HTTP 401','Tado token renewal failed; reconnect if necessary','Credential decryption failed'],true)?'authorization_failed':'refresh_failed';
            if(str_ends_with($reason,'; previous inventory retained'))$status='incomplete_inventory';
            $message=$reason;
            $retry=(int)($failure['retry_at'] ?? 0); $retry=$retry>$now?$retry:null; // Monitoring cooldown; manual refresh can still be attempted.
        } elseif (!$at || $now-$at > max(180,3*$interval)) {
            $status='stale'; $message=$at?'Provider data may be outdated; no recent successful synchronization.':'Waiting for first successful synchronization.';
        }
        if($status==='stale' && $at && Environment::name()!=='legacy'){
            $unit='climate-control-'.Environment::name().'-monitor.timer';
            $heartbeat=Environment::monitorState().'/cloud-monitor-heartbeat';
            $seen=is_readable($heartbeat)?(int)@file_get_contents($heartbeat):0;
            if(is_file('/etc/systemd/system/'.$unit)&&!is_link('/etc/systemd/system/timers.target.wants/'.$unit)&&(!$seen||$now-$seen>180)){
                $status='monitoring_paused';$message='Automatic monitoring is not enabled and no recent monitor run was observed. Manual refresh remains available.';
            }
        }
        if($status==='operational' && ($row['connection_type']??'cloud')==='cloud'){
            $homes=json_decode($row['cache_json']??'null',true);$usable=false;
            if(is_array($homes)&&array_is_list($homes))foreach($homes as $home){
                if(is_array($home)&&(!empty($home['zones'])||!empty($home['devices']))){$usable=true;break;}
            }
            if(!$usable){$status='incomplete_inventory';$message='Cloud cache contains no zones or devices. Verify the connected Tado account and its homes; historical inventory is not live data.';}
        }
        return ['status'=>$status,'reason'=>$message,'last_success_at'=>$at?:null,'last_failure_at'=>$failedAt?:null,'next_refresh_at'=>$retry,'retry_is_monitoring_only'=>$retry!==null && !in_array($status,['rate_limited','budget_exhausted'],true)];
    }
}
