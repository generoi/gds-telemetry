<?php

namespace GeneroWP\Telemetry;

final class Config
{
    public const VERSION = '0.1.1';

    public const DEFAULT_CARDINALITY_CAP = 500;

    public const DEFAULT_RETENTION_DAYS = 7;

    public const DEFAULT_UNFLUSHED_RETENTION_DAYS = 14;

    public static function aktioEndpoint(): string
    {
        $raw = self::setting('GDS_TELEMETRY_AKTIO_ENDPOINT');
        $endpoint = apply_filters('gds/telemetry/aktio_endpoint', $raw);

        return is_string($endpoint) ? trim($endpoint) : '';
    }

    public static function aktioToken(): string
    {
        $raw = self::setting('GDS_TELEMETRY_AKTIO_TOKEN');
        $token = apply_filters('gds/telemetry/aktio_token', $raw);

        return is_string($token) ? trim($token) : '';
    }

    public static function cardinalityCap(string $metric): int
    {
        $cap = apply_filters('gds/telemetry/daily_cardinality_cap', self::DEFAULT_CARDINALITY_CAP, $metric);

        return is_int($cap) && $cap > 0 ? $cap : self::DEFAULT_CARDINALITY_CAP;
    }

    public static function retentionDays(): int
    {
        $days = apply_filters('gds/telemetry/retention_days', self::DEFAULT_RETENTION_DAYS);

        return is_int($days) && $days >= 1 ? $days : self::DEFAULT_RETENTION_DAYS;
    }

    public static function unflushedRetentionDays(): int
    {
        $days = apply_filters('gds/telemetry/unflushed_retention_days', self::DEFAULT_UNFLUSHED_RETENTION_DAYS);

        return is_int($days) && $days >= 1 ? $days : self::DEFAULT_UNFLUSHED_RETENTION_DAYS;
    }

    private static function setting(string $name): string
    {
        if (defined($name)) {
            $val = constant($name);

            return is_string($val) ? trim($val) : '';
        }

        $env = getenv($name);
        if (is_string($env) && $env !== '') {
            return trim($env);
        }

        if (isset($_ENV[$name]) && is_string($_ENV[$name]) && $_ENV[$name] !== '') {
            return trim($_ENV[$name]);
        }

        return '';
    }
}
