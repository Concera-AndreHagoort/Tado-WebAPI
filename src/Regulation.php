<?php

declare(strict_types=1);

namespace Climate;

/** Time-weighted tracking and observed reliability metrics over bounded intervals. */
final class Regulation
{
    /** Calculate metrics without bridging missing observations or setpoint changes. */
    public static function calculate(array $points, int $start, int $end, string $kind, int $settling = 1800): array
    {
        $seconds = $absolute = $squared = $bias = $steady = $steadyIn = 0;
        $max = $min = null;
        $failures = $repairs = $repairSeconds = $cycles = $cycleSeconds = 0;
        $failureAt = $previousFailure = $targetSince = null;
        $demandSeconds = $demandIntegral = 0;
        for ($i = 0; $i + 1 < count($points); $i++) {
            $a = $points[$i];
            $b = $points[$i + 1];
            $dt = $b['at'] - $a['at'];
            if ($dt <= 0 || $dt > 180 || $a['state'] === null || $b['state'] === null) {
                $failureAt = $previousFailure = $targetSince = null;
                continue;
            }
            $left = max($start, $a['at']);
            $right = min($end, $b['at']);
            $duration = max(0, $right - $left);
            if (!$duration) continue;
            if ($kind === 'device') {
                if ($b['at'] >= $start && $b['at'] <= $end && $a['state'] === 'online' && $b['state'] === 'offline') {
                    $failures++;
                    if ($previousFailure !== null) {
                        $cycles++;
                        $cycleSeconds += $b['at'] - $previousFailure;
                    }
                    $failureAt = $previousFailure = $b['at'];
                } elseif ($a['state'] === 'offline' && $b['state'] === 'online' && $failureAt !== null) {
                    $repairs++;
                    $repairSeconds += $b['at'] - $failureAt;
                    $failureAt = null;
                }
                continue;
            }
            if ($targetSince === null || $i === 0 || $points[$i - 1]['target'] !== $a['target']) {
                $targetSince = $a['at'];
            }
            $error = $a['temperature'] - $a['target'];
            $seconds += $duration;
            $absolute += abs($error) * $duration;
            $squared += $error ** 2 * $duration;
            $bias += $error * $duration;
            $max = max($max ?? $error, $error);
            $min = min($min ?? $error, $error);
            $stableDuration = max(0, $right - max($left, $targetSince + $settling));
            $steady += $stableDuration;
            if ($a['state'] === 'in_range') $steadyIn += $stableDuration;
            if (is_numeric($a['demand'] ?? null) && $a['demand'] >= 0 && $a['demand'] <= 100) {
                $demandSeconds += $duration;
                $demandIntegral += $a['demand'] * $duration;
            }
        }
        return $kind === 'device' ? [
            'observed_failures' => $failures, 'completed_repairs' => $repairs,
            'completed_failure_cycles' => $cycles,
            'mttr_seconds' => $repairs ? $repairSeconds / $repairs : null,
            'mean_failure_interval_seconds' => $cycles ? $cycleSeconds / $cycles : null,
        ] : [
            'mae_c' => $seconds ? $absolute / $seconds : null,
            'rmse_c' => $seconds ? sqrt($squared / $seconds) : null,
            'bias_c' => $seconds ? $bias / $seconds : null,
            'overshoot_c' => $max === null ? null : max(0, $max),
            'undershoot_c' => $min === null ? null : max(0, -$min),
            'iae_c_hours' => $seconds ? $absolute / 3600 : null,
            'ise_c2_hours' => $seconds ? $squared / 3600 : null,
            'steady_seconds' => $steady,
            'steady_tir_percentage' => $steady ? 100 * $steadyIn / $steady : null,
            'settling_exclusion_seconds' => $settling,
            'mean_heating_demand_percentage' => $demandSeconds ? $demandIntegral / $demandSeconds : null,
        ];
    }
}
