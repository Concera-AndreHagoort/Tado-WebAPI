<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

require_once __DIR__ . "/ProviderHealth.php";
require_once __DIR__ . "/ProviderSync.php";

final class ProviderDisabled extends \DomainException {}

/** Tenant-scoped provider connections and stable home routing. */
final class Accounts
{
    public static function rows(\PDO $db, string $tenant): array
    {
        $q = $db->prepare('SELECT a.*,s.daily_request_limit,s.minimum_refresh_interval,s.rate_limited_until,l.kind AS local_kind,l.host AS local_host,l.port AS local_port,l.model AS local_model,l.interval_seconds AS local_interval,l.last_success AS local_success,l.last_error AS local_error,l.consecutive_failures AS local_failures,h.bridge_id AS linked_hap_bridge_id,h.cloud_account_id,h.cloud_bridge_serial,h.legacy_candidate FROM provider_accounts a LEFT JOIN provider_sync_settings s USING(tenant_id,account_id) LEFT JOIN local_provider_settings l USING(tenant_id,account_id) LEFT JOIN hap_connection_settings h USING(tenant_id,account_id) WHERE a.tenant_id=? ORDER BY a.account_id');
        $q->execute([$tenant]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function enabled(array $row): bool
    {
        return (bool)($row['enabled'] ?? true);
    }

    public static function requireEnabled(array $row): void
    {
        if (!self::enabled($row)) throw new ProviderDisabled('Provider account disabled');
    }

    /** Choose the freshest connected account for each home, with deterministic ties. */
    public static function merge(array $rows): array
    {
        usort($rows, static fn($a,$b) => ((int)$b['cache_at'] <=> (int)$a['cache_at']) ?: ((int)$a['account_id'] <=> (int)$b['account_id']));
        $homes = [];
        foreach ($rows as $row) {
            if (empty($row['token_box'])) continue;
            foreach (json_decode($row['cache_json'] ?? '[]',true,512,JSON_THROW_ON_ERROR) as $home) {
                $id = (string)$home['id'];
                if (isset($homes[$id])) {
                    $at=(int)($home['_observed_at'] ?? $row['cache_at']);
                    $enabled = self::enabled($row);
                    $existingEnabled = $homes[$id]['provider_enabled'];
                    if ($existingEnabled && !$enabled) continue;
                    if ($existingEnabled === $enabled && ($homes[$id]['cache_at'] > $at || ($homes[$id]['cache_at']===$at && (int)$homes[$id]['account_id'] <= (int)$row['account_id']))) continue;
                }
                $home['provider_enabled'] = self::enabled($row);
                $home['account_id'] = (string)$row['account_id'];
                $home['cache_at'] = (int)($home['_observed_at'] ?? $row['cache_at']);
                $homes[$id] = $home;
            }
        }
        ksort($homes,SORT_NATURAL);
        return array_values($homes);
    }

    /** Cached inventory and expired authorization attempts are not active connections. */
    public static function removalBlocker(array $row, int $now): ?string
    {
        if ((string)$row['account_id']==='1') return 'The default provider cannot be removed';
        if (($row['connection_type']??'cloud')!=='cloud' || ($row['hap_bridge_id']??null)!==null) return 'Provider has a local HAP association';
        if (($row['token_box']??'')!=='') return 'Disconnect the stored Cloud authorization first';
        if (($row['pending_box']??'')!=='' && (int)($row['pending_until']??0)>$now) return 'Cancel the pending Cloud authorization first';
        return null;
    }

    /** Account membership is independent of the account selected for merged inventory. */
    public static function summaries(array $rows, ?array $config = null): array
    {
        $result = [];
        foreach ($rows as $row) {
            $connected = !empty($row['token_box']);
            $homes = [];
            if ($connected) {
                foreach (json_decode($row['cache_json'] ?? '[]', true, 512, JSON_THROW_ON_ERROR) as $home) {
                    $id = (string)$home['id'];
                    $homes[$id] = ['id'=>$id, 'name'=>$home['name'] ?? ''];
                }
            }
            $result[] = ['id'=>(string)$row['account_id'], 'name'=>$row['name'], 'connected'=>$connected, 'enabled'=>self::enabled($row),
                'can_remove'=>self::removalBlocker($row,time())===null, 'connection_type'=>$row['connection_type']??'cloud', 'hap_bridge_id'=>$row['hap_bridge_id']??null, 'cache_at'=>(int)$row['cache_at'], 'homes'=>array_values($homes), 'cloud_account_id'=>$row['cloud_account_id']??null, 'cloud_bridge_serial'=>$row['cloud_bridge_serial']??null, 'integrated_hap'=>!empty($row['hap_bridge_id'])&&($row['linked_hap_bridge_id']??null)===$row['hap_bridge_id']&&!empty($row['cloud_bridge_serial'])];
            if (($row['connection_type']??'cloud')==='local') {
                $r=&$result[array_key_last($result)];$r['connected']=true;$r['can_remove']=false;$r['cache_at']=(int)$row['local_success'];$r['local_kind']=$row['local_kind'];$r['local_host']=$row['local_host'];$r['local_port']=(int)$row['local_port'];$r['local_model']=$row['local_model'];$r['local_interval']=(int)$row['local_interval'];$r['local_failures']=(int)($row['local_failures']??0);$r['health']=['status'=>!self::enabled($row)?'disabled':($row['local_error']?'refresh_failed':((int)$row['local_success']>0&&time()-(int)$row['local_success']<=max(300,(int)$row['local_interval']*3)?'operational':'stale')),'reason'=>$row['local_error']??''];unset($r);continue;
            }
            if ($config !== null) {
                $effective=ProviderSync::effective($config,$row);
                $health=ProviderHealth::describe($row,$effective['daily_request_limit'],time(),ProviderHealth::read((string)$row['tenant_id'],(string)$row['account_id']),$effective['minimum_refresh_interval']);
                $result[array_key_last($result)]['quota_limit']=$effective['daily_request_limit'];
                $result[array_key_last($result)]['quota_used']=($row['quota_day']??'')===gmdate('Y-m-d')?(int)$row['quota_used']:0;
                $result[array_key_last($result)]['minimum_refresh_interval']=$effective['minimum_refresh_interval'];
                if (!$config['enabled'] && $connected) { $health['status']='disabled'; $health['reason']='Provider disabled in configuration.'; $health['next_refresh_at']=null; $health['retry_is_monitoring_only']=false; }
                $result[array_key_last($result)]['health']=$health;
            }
        }
        return $result;
    }

    public static function homes(\PDO $db, string $tenant): array
    {
        return self::merge(self::rows($db,$tenant));
    }

    public static function inventory(\PDO $db, string $tenant): array
    {
        $homes = self::homes($db,$tenant);
        $at = $homes ? min(array_column($homes,'cache_at')) : 0;
        return Inventory::project(['homes'=>$homes],$at);
    }

    public static function route(\PDO $db, string $tenant, string $zone): string
    {
        if (!preg_match('/^tado_gen1:([0-9]+):([0-9]+)$/D',$zone,$m)) throw new \InvalidArgumentException('Invalid zone');
        foreach (self::homes($db,$tenant) as $home) {
            if ((string)$home['id'] === $m[1]) {
                if (!$home['provider_enabled']) throw new ProviderDisabled('Provider account disabled');
                return $home['account_id'];
            }
        }
        throw new \InvalidArgumentException('Unknown home');
    }

    /** Allocate an account under the tenant lock; never expose encrypted tokens. */
    public static function create(\PDO $db, string $tenant, string $name, ?callable $beforeCommit = null): string
    {
        if (trim($name)==='' || strlen($name)>150) throw new \InvalidArgumentException('Invalid account name');
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE'); $q->execute([$tenant]);
            if (!$q->fetchColumn()) throw new \InvalidArgumentException('Unknown tenant');
            $q=$db->prepare('SELECT COALESCE(MAX(account_id),0)+1 FROM provider_accounts WHERE tenant_id=?'); $q->execute([$tenant]);
            $id=(string)$q->fetchColumn();
            $db->prepare('INSERT INTO provider_accounts (tenant_id,account_id,name) VALUES (?,?,?)')->execute([$tenant,$id,trim($name)]);
            if ($beforeCommit !== null) $beforeCommit($id);
            $db->commit(); return $id;
        } catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }

    public static function rename(\PDO $db, string $tenant, string $id, string $name): void
    {
        if (trim($name)==='' || strlen($name)>150) throw new \InvalidArgumentException('Invalid account name');
        $q=$db->prepare('SELECT account_id FROM provider_accounts WHERE tenant_id=? AND account_id=?'); $q->execute([$tenant,$id]);
        if (!$q->fetchColumn()) throw new \InvalidArgumentException('Unknown provider account');
        $db->prepare('UPDATE provider_accounts SET name=? WHERE tenant_id=? AND account_id=?')->execute([trim($name),$tenant,$id]);
    }

    /** Serialize the pause transition with refresh, authorization and control. */
    public static function setEnabled(\PDO $db, string $tenant, string $id, bool $enabled): void
    {
        $lock = Environment::lockName($tenant);
        $q=$db->prepare('SELECT GET_LOCK(?,5)'); $q->execute([$lock]);
        if (!$q->fetchColumn()) throw new \DomainException('Tado account busy');
        try {
            $q=$db->prepare('SELECT account_id FROM provider_accounts WHERE tenant_id=? AND account_id=?'); $q->execute([$tenant,$id]);
            if (!$q->fetchColumn()) throw new \InvalidArgumentException('Unknown provider account');
            $db->prepare('UPDATE provider_accounts SET enabled=? WHERE tenant_id=? AND account_id=?')->execute([(int)$enabled,$tenant,$id]);
        } finally {
            $q=$db->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]);
        }
    }

    public static function hidden(\PDO $db, string $user): array
    {
        $q=$db->prepare('SELECT home_id FROM user_hidden_homes WHERE user_id=? ORDER BY home_id'); $q->execute([$user]);
        return $q->fetchAll(\PDO::FETCH_COLUMN);
    }

    public static function setVisible(\PDO $db, string $tenant, string $user, string $id, bool $visible): void
    {
        $known = array_map('strval', array_column(self::homes($db,$tenant),'id'));
        if (!in_array($id,$known,true)) throw new \InvalidArgumentException('Unknown home preference');
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT id FROM users WHERE tenant_id=? AND id=? FOR UPDATE'); $q->execute([$tenant,$user]);
            if (!$q->fetchColumn()) throw new \InvalidArgumentException('Unknown user');
            if ($visible) $db->prepare('DELETE FROM user_hidden_homes WHERE user_id=? AND home_id=?')->execute([$user,$id]);
            else $db->prepare('INSERT INTO user_hidden_homes (user_id,home_id) VALUES (?,?) ON DUPLICATE KEY UPDATE home_id=VALUES(home_id)')->execute([$user,$id]);
            $db->commit();
        } catch (\Throwable $e) { $db->rollBack(); throw $e; }
    }

    public static function saveHidden(\PDO $db, string $tenant, string $user, array $ids): void
    {
        $known=array_merge(array_map('strval',array_column(self::homes($db,$tenant),'id')),self::hidden($db,$user));
        foreach ($ids as $id) if (!is_string($id) || !in_array($id,$known,true)) throw new \InvalidArgumentException('Unknown home preference');
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT id FROM users WHERE tenant_id=? AND id=? FOR UPDATE'); $q->execute([$tenant,$user]);
            if (!$q->fetchColumn()) throw new \InvalidArgumentException('Unknown user');
            $db->prepare('DELETE FROM user_hidden_homes WHERE user_id=?')->execute([$user]);
            $q=$db->prepare('INSERT INTO user_hidden_homes (user_id,home_id) VALUES (?,?)');
            foreach (array_unique($ids) as $id) $q->execute([$user,$id]);
            $db->commit();
        } catch (\Throwable $e) { $db->rollBack(); throw $e; }
    }
}
