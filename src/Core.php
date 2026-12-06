<?php

declare(strict_types=1);

namespace Climate;

require_once __DIR__ . '/Environment.php';

/** Climate provider contract. */
interface Provider
{

    /**
     * Return supported simulator capabilities.
     *
     * @return array<mixed>
     */
    public function capabilities(): array;

    /**
     * Validate a simulated target temperature in Celsius.
     *
     * @param float $value
     * @return array<mixed>
     */
    public function setpoint(float $value): array;
}

/** Local simulated heating provider. */
final class Simulator implements Provider
{

    /**
     * Return supported simulator capabilities.
     *
     * @return array<mixed>
     */
    public function capabilities(): array
    {
        return ['temperature.read', 'temperature.write', 'mode.write'];
    }

    /**
     * Validate a simulated target temperature in Celsius.
     *
     * @param float $value
     * @return array<mixed>
     */
    public function setpoint(float $value): array
    {
        if (!is_finite($value) || $value < 5 || $value > 30) {
            throw new \InvalidArgumentException('Temperature must be 5–30 Celsius');
        }
        return ['target_temperature' => $value, 'mode' => 'heat'];
    }
}

/** Database and credential utilities. */
final class Core
{

    /**
     * Open the configured database connection.
     *
     * @return \PDO
     */
    public static function db(): \PDO
    {
        $c = require Environment::configFile();
        return new \PDO($c['dsn'], $c['user'], $c['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]);
    }

    /**
     * Generate a cryptographically random API key.
     *
     * @return string
     */
    public static function token(): string
    {
        return bin2hex(random_bytes(32));
    }
}
