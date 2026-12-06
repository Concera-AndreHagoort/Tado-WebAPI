<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

/** Validate provider-independent heating commands and translate to tado overlays. */
final class Control
{
    /** Physical writes are enabled unless explicitly disabled; invalid flags fail closed. */
    public static function enabled(array $config): bool
    {
        if (Environment::name() === 'beta') return false;
        $physical = $config['physical_control'] ?? [];
        return is_array($physical) && (!array_key_exists('enabled', $physical) || $physical['enabled'] === true);
    }

    /** Beta opt-in is limited to explicit permanent room setpoints, never legacy or equipment control. */
    public static function roomSetpointsEnabled(array $config): bool
    {
        return Environment::name() === 'beta'
            ? ($config['physical_control']['beta_room_setpoints'] ?? false) === true
            : (($config['physical_control']['enabled'] ?? false) === true && self::enabled($config));
    }

    /** Only authorized roles may control supported heating zones. */
    public static function allowed(array $config, string $role, mixed $type): bool
    {
        return self::enabled($config) && in_array($role, ['admin', 'operator'], true) && $type === 'HEATING';
    }

    /** Translate public zone commands to the existing validated and audited control path. */
    public static function zoneCommand(string $id, string $action, array $body): array
    {
        if (!preg_match('/^tado_gen1:[0-9]+:[0-9]+$/D', $id)) throw new \InvalidArgumentException('Invalid zone ID');
        $mode = $action === 'setpoint' ? 'manual' : ($body['mode'] ?? null);
        if ($mode === 'heat') $mode = 'manual';
        $command = ['zone_id' => $id, 'mode' => $mode];
        if ($mode === 'manual') {
            $command['temperature'] = $body['temperature'] ?? null;
            $command['override'] = $body['override'] ?? 'schedule';
            if (isset($body['minutes'])) $command['minutes'] = $body['minutes'];
        }
        self::overlay($command);
        return $command;
    }

    public static function overlay(array $body): ?array
    {
        $mode = $body['mode'] ?? null;
        if ($mode === 'schedule') return null;
        if ($mode === 'off') return ['setting'=>['type'=>'HEATING','power'=>'OFF'],'termination'=>['type'=>'MANUAL']];
        $t = $body['temperature'] ?? null;
        if ($mode !== 'manual' || (!is_int($t) && !is_float($t)) || !is_finite($t) || $t < 5 || $t > 25 || abs($t*10 - round($t*10)) > 1e-8) {
            throw new \InvalidArgumentException('Invalid heating setpoint (5–25°C, 0.1°C steps)');
        }
        $termination = match ($body['override'] ?? null) {
            'schedule' => ['type'=>'TADO_MODE'],
            'permanent' => ['type'=>'MANUAL'],
            'timer' => ['type'=>'TIMER','durationInSeconds'=>self::duration($body['minutes'] ?? null)],
            default => throw new \InvalidArgumentException('Invalid override'),
        };
        return ['setting'=>['type'=>'HEATING','power'=>'ON','temperature'=>['celsius'=>$t]],'termination'=>$termination];
    }

    private static function duration(mixed $minutes): int
    {
        if (!is_int($minutes) || $minutes < 15 || $minutes > 1440 || $minutes % 15 !== 0) throw new \InvalidArgumentException('Invalid timer duration');
        return $minutes * 60;
    }

    /** Verify observed overlay, not merely HTTP acceptance. */
    public static function verified(?array $overlay, array $state): bool
    {
        if ($overlay === null) return array_key_exists('overlay', $state) && $state['overlay'] === null;
        $actual = $state['overlay'] ?? [];
        if (($actual['setting']['power'] ?? null) !== $overlay['setting']['power']) return false;
        if (($actual['termination']['type'] ?? null) !== $overlay['termination']['type']) return false;
        if ($overlay['setting']['power'] === 'OFF') return true;
        return isset($actual['setting']['temperature']['celsius']) && abs($actual['setting']['temperature']['celsius'] - $overlay['setting']['temperature']['celsius']) < 0.01;
    }
}
