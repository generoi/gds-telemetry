<?php

namespace GeneroWP\Telemetry;

use GeneroWP\Telemetry\Collectors\AgentSearchCollector;
use GeneroWP\Telemetry\Collectors\Collector;
use GeneroWP\Telemetry\Collectors\GravityFormsCollector;
use GeneroWP\Telemetry\Collectors\SiteSearchCollector;
use GeneroWP\Telemetry\Providers\AktioProvider;
use GeneroWP\Telemetry\Providers\NullProvider;
use GeneroWP\Telemetry\Providers\Provider;

final class Plugin
{
    private static ?Store $store = null;

    private static ?Schedule $schedule = null;

    private static bool $booted = false;

    /**
     * @return list<Collector>
     */
    public static function collectors(): array
    {
        $collectors = [
            new AgentSearchCollector,
            new SiteSearchCollector,
            new GravityFormsCollector,
        ];

        $filtered = apply_filters('gds/telemetry/collectors', $collectors);
        if (! is_array($filtered)) {
            return $collectors;
        }

        return array_values(array_filter($filtered, static fn ($c): bool => $c instanceof Collector));
    }

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        foreach (self::collectors() as $collector) {
            $collector->register();
        }

        self::$schedule = new Schedule;
        self::$schedule->register();
    }

    public static function store(): Store
    {
        return self::$store ??= new Store;
    }

    public static function schedule(): Schedule
    {
        self::boot();

        return self::$schedule ??= new Schedule;
    }

    /**
     * Resolve the active telemetry provider.
     *
     * Defaults to AktioProvider when endpoint + token are configured, otherwise
     * NullProvider. Any plugin can swap or wrap the provider via the
     * `gds/telemetry/provider` filter.
     */
    public static function provider(): Provider
    {
        $aktio = new AktioProvider;
        $default = $aktio->isConfigured() ? $aktio : new NullProvider;

        $provider = apply_filters('gds/telemetry/provider', $default);

        return $provider instanceof Provider ? $provider : $default;
    }

    /**
     * Telemetry only writes to the database when a provider is configured (or
     * explicitly forced on via `gds/telemetry/enabled`), so installing the
     * mu-plugin without env vars has zero DB overhead.
     */
    public static function isEnabled(): bool
    {
        $default = self::provider()->isConfigured();

        return (bool) apply_filters('gds/telemetry/enabled', $default);
    }

    /**
     * Record a custom aggregate metric into the daily bucket store.
     *
     * @param  array<string, scalar>  $dims
     */
    public static function record(
        string $metric,
        array $dims,
        int $count = 1,
        float $sumValue = 0.0,
        ?string $day = null,
    ): bool {
        if (! self::isEnabled()) {
            return false;
        }

        return self::store()->record($metric, $dims, $count, $sumValue, $day);
    }
}
