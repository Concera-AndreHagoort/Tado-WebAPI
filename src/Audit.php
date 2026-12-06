<?php

declare(strict_types=1);

namespace Climate;

require_once __DIR__ . "/Accounts.php";

/** Tenant-scoped audit events; observations are separate from command intent and result. */
final class Audit
{
    private const CORRELATION_SECONDS = 900;
    private const FILTER_VALUES = [
        'origin' => ['gateway_webapp','gateway_api','external_provider','unknown'],
        'action' => ['command_intent','command_result','setting_observed','tolerance_save','tolerance_reset','simulator_setpoint','simulator_mode','device_observed','topology_change','provider_settings','room_settings','room_sync'],
        'outcome' => ['requested','verified','unconfirmed','observed','applied'],
    ];

    /** Accept only supported filters and bounded Unix timestamps. */
    public static function filters(array $query): array
    {
        $filters = [];
        foreach (self::FILTER_VALUES as $name => $values) {
            if (!array_key_exists($name,$query)) continue;
            if (!is_string($query[$name]) || !in_array($query[$name],$values,true)) {
                throw new \InvalidArgumentException('Invalid audit filter: ' . $name);
            }
            $filters[$name] = $query[$name];
        }
        foreach (['from','to'] as $name) {
            if (!array_key_exists($name,$query)) continue;
            $value = $query[$name];
            if (!is_string($value) || !ctype_digit($value) || strlen($value)>10) {
                throw new \InvalidArgumentException('Invalid audit timestamp');
            }
            $filters[$name] = (int)$value;
        }
        if (isset($filters['from'],$filters['to']) && $filters['from']>$filters['to']) {
            throw new \InvalidArgumentException('Invalid audit time range');
        }
        return $filters;
    }

    /** Attribute only authenticated identities. Never trust client-supplied forwarding headers. */
    public static function context(array $user, bool $browser, array $server): array
    {
        $ip = $server['REMOTE_ADDR'] ?? null;
        return [
            'origin' => $browser ? 'gateway_webapp' : 'gateway_api',
            'actor_id' => $user['user_id'],
            'api_key_id' => $user['key_id'],
            'ip_address' => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
            'confidence' => 'authenticated',
            'evidence' => $browser ? 'browser_session' : 'bearer_api_key',
        ];
    }

    /** Authorize audit independently of the UI preference. */
    public static function canRead(string $role): bool
    {
        return in_array($role, ['admin','operator'], true);
    }

    /** Validate a room or device against the authenticated tenant's inventory. */
    public static function validateScope(\PDO $db, string $tenant, string $scope, string $home, string $id): void
    {
        if (!in_array($scope,['zone','device'],true) || !ctype_digit($home) || strlen($home)>32 || $id==='' || strlen($id)>128) {
            throw new \InvalidArgumentException('Invalid audit scope');
        }
        foreach (Accounts::homes($db,$tenant) as $building) {
            if ((string)$building['id'] !== $home) continue;
            foreach ($building[$scope === 'zone' ? 'zones' : 'devices'] ?? [] as $entity) {
                $entityId = $scope === 'zone' ? 'tado_gen1:' . $home . ':' . $entity['id'] : ($entity['serialNo'] ?? null);
                if ($entityId === $id) return;
            }
        }
        throw new \InvalidArgumentException('Unknown audit entity');
    }

    /** Normalize only meaningful control settings; missing or offline state is unknown. */
    public static function settings(array $state): ?array
    {
        $power = $state['setting']['power'] ?? null;
        if (($state['link']['state'] ?? null) !== 'ONLINE' || !in_array($power, ['ON', 'OFF'], true)
            || !array_key_exists('overlay', $state)) {
            return null;
        }
        $overlay = $state['overlay'];
        $termination = $overlay['termination']['type'] ?? null;
        if ($overlay !== null && !in_array($termination, ['MANUAL', 'TIMER', 'TADO_MODE'], true)) {
            return null;
        }
        $target = $state['setting']['temperature']['celsius'] ?? null;
        if ($power === 'ON' && (!is_numeric($target) || !is_finite((float) $target))) {
            return null;
        }
        return ['power' => $power, 'target' => $power === 'ON' ? (float) $target : null, 'termination' => $termination];
    }

    /** Add an event without accepting arbitrary provider or request payloads. */
    public static function record(\PDO $db, string $tenant, string $home, string $scope, string $entity,
        string $action, string $outcome, array $context, ?array $before, ?array $after,
        ?string $commandId = null, ?string $toleranceId = null, ?int $observedAt = null, ?int $eventAt = null): void
    {
        $q = $db->prepare('INSERT INTO audit_events (tenant_id,home_id,entity_scope,entity_id,observed_at,event_at,action,outcome,origin,actor_id,api_key_id,ip_address,command_id,tolerance_id,confidence,evidence,before_json,after_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$tenant, $home, $scope, $entity, $observedAt ?? time(), $eventAt ?? ($context['confidence'] === 'authenticated' ? time() : null), $action, $outcome,
            $context['origin'], $context['actor_id'] ?? null, $context['api_key_id'] ?? null, $context['ip_address'] ?? null,
            $commandId, $toleranceId, $context['confidence'], $context['evidence'],
            $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
        if ($scope === 'zone') {
            $eventId = $db->lastInsertId();
            foreach (Accounts::homes($db,$tenant) as $building) {
                if ((string)$building['id'] !== $home) continue;
                foreach ($building['zones'] ?? [] as $zone) {
                    if ('tado_gen1:' . $home . ':' . $zone['id'] !== $entity) continue;
                    foreach ($zone['devices'] ?? [] as $device) {
                        $serial = $device['serialNo'] ?? null;
                        if (!is_string($serial) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$serial)) continue;
                        $db->prepare('INSERT INTO audit_event_devices (event_id,device_id) VALUES (?,?) ON DUPLICATE KEY UPDATE event_id=event_id')->execute([$eventId,$serial]);
                    }
                }
            }
        }
    }

    /** Compare decoded JSON objects independent of key order and numeric representation. */
    public static function same(?array $before, ?array $after): bool
    {
        if ($before === null || $after === null) return $before === $after;
        return $before == $after;
    }

    /** Classify a changed observation using exact, unique, bounded command evidence. */
    public static function correlate(array $commands, array $before, array $after, int $previousAt, int $at): array
    {
        $unknown = ['origin'=>'unknown','confidence'=>'unknown','evidence'=>'ambiguous_or_incomplete_command_history'];
        if ($at <= $previousAt) return [$unknown, null];
        if (!$commands) return [['origin'=>'external_provider','confidence'=>'observed','evidence'=>'provider_setting_transition'], null];
        if ($at - $previousAt > self::CORRELATION_SECONDS) return [$unknown, null];
        // Multiple commands, missing result or a failed command can never prove attribution.
        if (count($commands) !== 1) return [$unknown, null];
        $command = $commands[0];
        if ($command['outcome'] !== 'verified' || (int)$command['observed_at'] > $at
            || (int)$command['observed_at'] < $previousAt || !empty($command['already_observed'])
            || !self::same(json_decode($command['before_json'] ?? 'null', true), $before)
            || !self::same(json_decode($command['after_json'] ?? 'null', true), $after)) return [$unknown, null];
        return [['origin'=>$command['origin'],'actor_id'=>$command['actor_id'],'api_key_id'=>$command['api_key_id'],
            'ip_address'=>$command['ip_address'],'confidence'=>'correlated','evidence'=>'unique_verified_command_match'], (string)$command['command_id']];
    }

    /** Called under the provider lock and the existing monitoring transaction. */
    public static function observe(\PDO $db, string $tenant, array $homes, int $at, bool $complete = true): void
    {
        $seen = [];
        foreach ($homes as $home) {
            $homeId = (string)$home['id'];
            foreach ($home['zones'] ?? [] as $zone) {
                if (($zone['type'] ?? null) !== 'HEATING') continue;
                $zoneId = 'tado_gen1:' . $homeId . ':' . $zone['id'];
                $settings = self::settings($home['zone_states'][$zone['id']] ?? []);
                $keys = [$tenant,$homeId,$zoneId];
                $seen[$homeId . ':' . $zoneId] = true;
                $q = $db->prepare('SELECT observed_at,settings_json FROM audit_zone_baselines WHERE tenant_id=? AND home_id=? AND zone_id=? FOR UPDATE');
                $q->execute($keys);
                $previous = $q->fetch(\PDO::FETCH_ASSOC);
                if ($previous && (int)$previous['observed_at'] >= $at) continue;
                $before = $previous ? json_decode($previous['settings_json'] ?? 'null', true, 32, JSON_THROW_ON_ERROR) : null;
                if ($before !== null && $settings !== null && !self::same($before, $settings)) {
                    // Only commands requested since the previous sample can explain this transition.
                    $q = $db->prepare("SELECT c.id AS command_id, r.outcome, r.observed_at, r.origin, r.actor_id, r.api_key_id, r.ip_address, r.before_json, r.after_json, EXISTS (SELECT 1 FROM audit_events o WHERE o.tenant_id=c.tenant_id AND o.command_id=c.id AND o.action='setting_observed') AS already_observed FROM control_commands c LEFT JOIN audit_events r ON r.tenant_id=c.tenant_id AND r.command_id=c.id AND r.action='command_result' WHERE c.tenant_id=? AND c.zone_id=? AND c.requested_at>=? AND c.requested_at<=? ORDER BY c.id LIMIT 2");
                    $q->execute([$tenant,$zoneId,(int)$previous['observed_at'],$at]);
                    [$context,$commandId] = self::correlate($q->fetchAll(\PDO::FETCH_ASSOC), $before, $settings, (int)$previous['observed_at'], $at);
                    self::record($db,$tenant,$homeId,'zone',$zoneId,'setting_observed','observed',$context,$before,$settings,$commandId,null,$at);
                }
                $json = $settings === null ? null : json_encode($settings, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                $db->prepare('INSERT INTO audit_zone_baselines (tenant_id,home_id,zone_id,observed_at,settings_json) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=VALUES(observed_at),settings_json=VALUES(settings_json)')->execute([...$keys,$at,$json]);
            }
        }
        $observedHomes=array_map('strval',array_column($homes,'id'));
        $q = $db->prepare('SELECT home_id,zone_id FROM audit_zone_baselines WHERE tenant_id=?');
        $q->execute([$tenant]);
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (($complete || in_array($row['home_id'],$observedHomes,true)) && !isset($seen[$row['home_id'] . ':' . $row['zone_id']])) {
                $db->prepare('DELETE FROM audit_zone_baselines WHERE tenant_id=? AND home_id=? AND zone_id=?')->execute([$tenant,$row['home_id'],$row['zone_id']]);
            }
        }
    }

    /** Record changes to explicitly reported device connectivity or battery, once per observation. */
    public static function observeDevices(\PDO $db, string $tenant, array $homes, int $at): void
    {
        foreach ($homes as $home) {
            $homeId=(string)$home['id'];
            foreach ($home['devices'] ?? [] as $device) {
                $serial=$device['serialNo'] ?? null;
                if (!is_string($serial) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$serial)) continue;
                $keys=[$tenant,$homeId,$serial];
                $q=$db->prepare('SELECT observed_at,state_json FROM audit_device_baselines WHERE tenant_id=? AND home_id=? AND device_id=? FOR UPDATE');
                $q->execute($keys); $previous=$q->fetch(\PDO::FETCH_ASSOC);
                if ($previous && (int)$previous['observed_at'] >= $at) continue;
                $before=$previous ? json_decode($previous['state_json'],true,32,JSON_THROW_ON_ERROR) : [];
                $next=['online'=>is_bool($device['connectionState']['value']??null)?$device['connectionState']['value']:null,'battery'=>is_string($device['batteryState']??null)?$device['batteryState']:null];
                $oldValues=[]; $newValues=[];
                foreach ($next as $field=>$value) if ($value!==null && isset($before[$field]) && $before[$field]!==$value) { $oldValues[$field]=$before[$field]; $newValues[$field]=$value; }
                if ($newValues) {
                    self::record($db,$tenant,$homeId,'device',$serial,'device_observed','observed',['origin'=>'external_provider','confidence'=>'observed','evidence'=>'provider_device_state'],$oldValues,$newValues,null,null,$at);
                    $eventId=$db->lastInsertId();
                    foreach ($home['zones'] ?? [] as $zone) foreach ($zone['devices'] ?? [] as $member) if (($member['serialNo']??null)===$serial) {
                        $db->prepare('INSERT INTO audit_event_zones (event_id,zone_id) VALUES (?,?) ON DUPLICATE KEY UPDATE event_id=event_id')->execute([$eventId,'tado_gen1:'.$homeId.':'.$zone['id']]);
                    }
                }
                $db->prepare('INSERT INTO audit_device_baselines (tenant_id,home_id,device_id,observed_at,state_json) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=VALUES(observed_at),state_json=VALUES(state_json)')->execute([...$keys,$at,json_encode($next,JSON_THROW_ON_ERROR)]);
            }
        }
    }

    /** Query tenant-scoped audit history; bounded pages with a stable ID cursor. */
    public static function read(\PDO $db, string $tenant, ?string $home, ?string $scope, ?string $entity, ?string $cursor, array $filters = []): array
    {
        $sql = 'SELECT audit_events.*, (SELECT u.email FROM users u WHERE u.id=audit_events.actor_id AND u.tenant_id=audit_events.tenant_id) AS actor_name FROM audit_events WHERE tenant_id=?';
        $params = [$tenant];
        if (isset($filters['hidden_homes']) && $filters['hidden_homes']) {
            $sql .= ' AND home_id NOT IN (' . implode(',',array_fill(0,count($filters['hidden_homes']),'?')) . ')';
            array_push($params,...$filters['hidden_homes']);
        }
        if ($home !== null && $scope === null) { $sql .= ' AND home_id=?'; $params[]=$home; }
        elseif ($home !== null) {
            $sql .= ' AND home_id=? AND ((entity_scope=? AND entity_id=?)';
            array_push($params,$home,$scope,$entity);
            if ($scope === 'device') {
                $sql .= " OR (entity_scope='zone' AND EXISTS (SELECT 1 FROM audit_event_devices d WHERE d.event_id=audit_events.id AND d.device_id=?))";
                $params[] = $entity;
            }
            if ($scope === 'zone') {
                $sql .= " OR (entity_scope='device' AND EXISTS (SELECT 1 FROM audit_event_zones z WHERE z.event_id=audit_events.id AND z.zone_id=?))";
                $params[]=$entity;
            }
            $sql .= ')';
        }
        foreach (array_keys(self::FILTER_VALUES) as $field) {
            if (isset($filters[$field])) { $sql .= ' AND ' . $field . '=?'; $params[] = $filters[$field]; }
        }
        if (isset($filters['from'])) { $sql .= ' AND observed_at>=?'; $params[] = $filters['from']; }
        if (isset($filters['to'])) { $sql .= ' AND observed_at<=?'; $params[] = $filters['to']; }
        if ($cursor !== null) {
            $q=$db->prepare('SELECT observed_at FROM audit_events WHERE tenant_id=? AND id=?');
            $q->execute([$tenant,$cursor]); $at=$q->fetchColumn();
            if ($at===false) throw new \InvalidArgumentException('Invalid audit cursor');
            $sql .= ' AND (observed_at<? OR (observed_at=? AND id<?))';
            array_push($params,$at,$at,$cursor);
        }
        $q = $db->prepare($sql . ' ORDER BY observed_at DESC,id DESC LIMIT 101');
        $q->execute($params);
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $more = count($rows) > 100;
        if ($more) array_pop($rows);
        foreach ($rows as &$row) {
            foreach (['id','actor_id','api_key_id','command_id','tolerance_id'] as $field) {
                if ($row[$field] !== null) $row[$field] = (string)$row[$field];
            }
            foreach (['before','after'] as $field) {
                $row[$field] = json_decode($row[$field . '_json'] ?? 'null', true, 32, JSON_THROW_ON_ERROR);
                unset($row[$field . '_json']);
            }
        }
        unset($row);
        return ['events'=>$rows,'next_cursor'=>$more ? (string)end($rows)['id'] : null];
    }
}
