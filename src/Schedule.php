<?php

namespace GeneroWP\Telemetry;

/**
 * Hourly batch flush from the main site's cron: on multisite every active
 * sub-site is visited so low-traffic sites still flush reliably.
 */
final class Schedule
{
    public const HOOK = 'gds_telemetry_flush';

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
        if (is_main_site() && ! wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time(), 'hourly', self::HOOK);
        }
    }

    /**
     * Flush all sites on the installation.
     *
     * @return int Total rows delivered and marked flushed.
     */
    public function run(?int $now = null): int
    {
        $now ??= time();
        $sites = is_multisite()
            ? array_map('intval', get_sites(['fields' => 'ids', 'number' => 0, 'archived' => 0, 'deleted' => 0, 'spam' => 0]))
            : [get_current_blog_id()];

        $total = 0;
        foreach ($sites as $site) {
            if (is_multisite()) {
                switch_to_blog($site);
            }
            try {
                $total += $this->flushSite($now);
            } finally {
                if (is_multisite()) {
                    restore_current_blog();
                }
            }
        }

        return $total;
    }

    /**
     * Flush pending aggregate rows for the current site to the active provider.
     */
    public function flushSite(?int $now = null): int
    {
        $now ??= time();
        $store = Plugin::store();
        $provider = Plugin::provider();

        if (! $provider->isConfigured()) {
            return 0;
        }

        $flushedTotal = 0;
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
            ], $pending);

            if (! $provider->send($payloadRows, $context)) {
                break;
            }

            $store->markFlushed($pending, $flushedAt);
            $flushedTotal += count($pending);

            if (count($pending) < self::BATCH_SIZE) {
                break;
            }
        }

        $store->prune($now);

        return $flushedTotal;
    }
}
