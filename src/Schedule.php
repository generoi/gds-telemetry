<?php

namespace GeneroWP\Telemetry;

/**
 * Hourly batch flush from the main site's cron: on multisite every active
 * sub-site in the current network is visited so low-traffic sites still flush
 * reliably. Uses a MySQL advisory lock to prevent overlapping cron flushes.
 */
final class Schedule
{
    public const HOOK = 'gds_telemetry_flush';

    public const LOCK_NAME = 'gds_telemetry_flush';

    public const BATCH_SIZE = 500;

    public const MAX_BATCHES_PER_RUN = 10;

    public function register(): void
    {
        add_action('init', [$this, 'ensure']);
        add_action(self::HOOK, function (): void {
            $this->run(time());
        });
    }

    public function ensure(): void
    {
        if (! Plugin::isEnabled()) {
            return;
        }

        if (is_main_site() && ! wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time(), 'hourly', self::HOOK);
        }
    }

    /**
     * Flush all sites on the installation (or current network on multisite).
     *
     * Stops early if the shared provider endpoint fails so a down receiver
     * cannot stall multisite cron across dozens of blogs.
     *
     * @return int Total rows delivered and marked flushed.
     */
    public function run(?int $now = null): int
    {
        $now ??= time();

        if (! $this->acquireLock()) {
            return 0;
        }

        try {
            $sites = is_multisite()
                ? array_map('intval', get_sites([
                    'fields' => 'ids',
                    'number' => 0,
                    'network_id' => get_current_network_id(),
                    'archived' => 0,
                    'deleted' => 0,
                    'spam' => 0,
                ]))
                : [get_current_blog_id()];

            $total = 0;
            foreach ($sites as $site) {
                if (is_multisite()) {
                    switch_to_blog($site);
                }

                $deliveryFailed = false;
                try {
                    $result = $this->flushSiteWithStatus($now);
                    $total += $result['flushed'];
                    $deliveryFailed = $result['failed'];
                } catch (\Throwable $e) {
                    do_action('gds/telemetry/flush_failed', Plugin::provider(), $e, []);
                } finally {
                    if (is_multisite()) {
                        restore_current_blog();
                    }
                }

                if ($deliveryFailed) {
                    break;
                }
            }

            return $total;
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * Flush pending aggregate rows for the current site to the active provider.
     */
    public function flushSite(?int $now = null): int
    {
        return $this->flushSiteWithStatus($now)['flushed'];
    }

    /**
     * @return array{flushed: int, failed: bool}
     */
    private function flushSiteWithStatus(?int $now = null): array
    {
        $now ??= time();
        $store = Plugin::store();
        $provider = Plugin::provider();

        if (! $provider->isConfigured()) {
            return ['flushed' => 0, 'failed' => false];
        }

        $flushedTotal = 0;
        $failed = false;
        $sentAt = gmdate(DATE_ATOM, $now);
        $flushedAt = gmdate('Y-m-d H:i:s', $now);

        $context = [
            'site_url' => Site::siteUrl(),
            'host' => Site::host(),
            'blog_id' => get_current_blog_id(),
            'sent_at' => $sentAt,
        ];

        for ($i = 0; $i < self::MAX_BATCHES_PER_RUN; $i++) {
            $pending = $store->pending(self::BATCH_SIZE);
            if ($pending === []) {
                break;
            }

            $payloadRows = array_map(static fn (array $row): array => [
                'day' => $row['day'],
                'metric' => $row['metric'],
                'dim_hash' => $row['dim_hash'],
                'dims' => $row['dims'],
                'count' => $row['count'],
                'sum_value' => $row['sum_value'],
                'updated_at' => $row['updated_at'],
            ], $pending);

            if (! $provider->send($payloadRows, $context)) {
                $failed = true;
                break;
            }

            $store->markFlushed($pending, $flushedAt);
            $flushedTotal += count($pending);

            if (count($pending) < self::BATCH_SIZE) {
                break;
            }
        }

        $store->prune($now);

        return ['flushed' => $flushedTotal, 'failed' => $failed];
    }

    private function acquireLock(): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::LOCK_NAME));

        return (int) $got === 1;
    }

    private function releaseLock(): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::LOCK_NAME));
    }
}
