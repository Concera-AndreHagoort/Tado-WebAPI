<?php

declare(strict_types=1);

namespace Climate;

/** Persistent, tenant-isolated temperature tolerance settings. */
final class Tolerances
{
    /** Validate a scope and its identifiers against the current tenant inventory. */
    public static function validateScope(\PDO $db, string $tenant, string $scope, string $home, string $id): void
    {
        if ($scope === 'tenant' && $home === '' && $id === '') {
            return;
        }
        if (!in_array($scope, ['home', 'zone', 'device'], true) || !ctype_digit($home) || strlen($home) > 32) {
            throw new \InvalidArgumentException('Invalid settings scope');
        }
        $query = $db->prepare('SELECT cache_json, cache_at FROM tado_accounts WHERE tenant_id=?');
        $query->execute([$tenant]);
        $row = $query->fetch(\PDO::FETCH_ASSOC) ?: [];
        $inventory = Inventory::project(['homes' => json_decode($row['cache_json'] ?? '[]', true, 512, JSON_THROW_ON_ERROR)], (int) ($row['cache_at'] ?? 0));
        foreach ($inventory['homes'] as $building) {
            if ($building['id'] !== $home) {
                continue;
            }
            if ($scope === 'home' && $id === '') {
                return;
            }
            foreach ($building[$scope === 'zone' ? 'zones' : 'devices'] as $entity) {
                if ($scope === 'zone' && $entity['id'] === $id) {
                    return;
                }
                if ($scope === 'device' && $entity['serial'] === $id && in_array($entity['type'], ['RU02', 'SU02', 'SU02B', 'VA02'], true)) {
                    return;
                }
            }
        }
        throw new \InvalidArgumentException('Unknown or unsupported settings entity');
    }

    /** Resolve the most specific configured pair; device reports have no temperature data yet. */
    public static function resolve(array $rows, string $scope, string $home, string $id): array
    {
        $result = ['lower' => 0.2, 'upper' => 0.2, 'source' => 'system', 'explicit' => false];
        foreach (['tenant', 'home', 'zone', 'device'] as $level) {
            foreach ($rows as $row) {
                if ($row['scope'] !== $level || ($level !== 'tenant' && $row['home_id'] !== $home)) {
                    continue;
                }
                if (in_array($level, ['zone', 'device'], true) && ($level !== $scope || $row['entity_id'] !== $id)) {
                    continue;
                }
                if ($scope === 'tenant' && $level !== 'tenant') {
                    continue;
                }
                $result = ['lower' => (float) $row['lower_tolerance'], 'upper' => (float) $row['upper_tolerance'], 'source' => $level, 'explicit' => $level === $scope];
            }
        }
        return $result;
    }

    /** Read all settings for the authenticated tenant. */
    public static function read(\PDO $db, string $tenant): array
    {
        $query = $db->prepare('SELECT scope,home_id,entity_id,lower_tolerance,upper_tolerance FROM performance_tolerances WHERE tenant_id=?');
        $query->execute([$tenant]);
        return $query->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Validate a numeric tolerance in degrees Celsius. */
    public static function number(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0 || $value > 5) {
            throw new \InvalidArgumentException('Tolerance must be a number between 0 and 5');
        }
        return round((float) $value, 2);
    }

    /** Save or reset a pair and record the authenticated actor atomically. */
    public static function save(\PDO $db, string $tenant, string $user, string $scope, string $home, string $id, array $body, array $context): void
    {
        if ($scope === 'device') {
            throw new \InvalidArgumentException('Device configuration is read-only');
        }
        $reset = ($body['inherit'] ?? false) === true;
        $lower = $reset ? null : self::number($body['lower'] ?? null);
        $upper = $reset ? null : self::number($body['upper'] ?? null);
        $db->beginTransaction();
        try {
            $keys = [$tenant, $scope, $home, $id];
            $query = $db->prepare('SELECT lower_tolerance,upper_tolerance FROM performance_tolerances WHERE tenant_id=? AND scope=? AND home_id=? AND entity_id=? FOR UPDATE');
            $query->execute($keys);
            $before = $query->fetch(\PDO::FETCH_ASSOC) ?: null;
            if ($reset) {
                $db->prepare('DELETE FROM performance_tolerances WHERE tenant_id=? AND scope=? AND home_id=? AND entity_id=?')->execute($keys);
            } else {
                $db->prepare('INSERT INTO performance_tolerances (tenant_id,scope,home_id,entity_id,lower_tolerance,upper_tolerance) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE lower_tolerance=?,upper_tolerance=?')->execute([...$keys,$lower,$upper,$lower,$upper]);
            }
            $db->prepare('INSERT INTO performance_tolerance_audit (tenant_id,user_id,change_json) VALUES (?,?,?)')->execute([$tenant,$user,json_encode(['scope'=>$scope,'home'=>$home,'id'=>$id,'before'=>$before,'after'=>$reset ? null : ['lower'=>$lower,'upper'=>$upper]], JSON_THROW_ON_ERROR)]);
            $auditId = $db->lastInsertId();
            require_once __DIR__ . '/Audit.php';
            $auditBefore = $before === null ? null : ['lower'=>(float)$before['lower_tolerance'],'upper'=>(float)$before['upper_tolerance']];
            Audit::record($db,$tenant,$home,$scope,$id,$reset ? 'tolerance_reset' : 'tolerance_save','applied',$context,$auditBefore,$reset ? null : ['lower'=>$lower,'upper'=>$upper],null,$auditId);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
