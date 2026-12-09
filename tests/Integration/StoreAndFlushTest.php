<?php

namespace GeneroWP\Telemetry\Tests\Integration;

use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Providers\AktioProvider;
use GeneroWP\Telemetry\Providers\NullProvider;
use GeneroWP\Telemetry\Schedule;
use GeneroWP\Telemetry\Store;
use GeneroWP\Telemetry\Tests\Support\TestCase;

class StoreAndFlushTest extends TestCase
{
    public function test_aggregates_repeated_events_and_reopens_flushed_buckets(): void
    {
        $store = Plugin::store();
        $store->record('site_search', ['query' => 'valve', 'zero_result' => 0], 1, 5.0, '2026-12-09', '2026-12-09 10:00:00');
        $store->record('site_search', ['query' => 'valve', 'zero_result' => 0], 1, 7.0, '2026-12-09', '2026-12-09 10:05:00');

        $pending = $store->pending();
        $this->assertCount(1, $pending);
        $this->assertSame(2, $pending[0]['count']);
        $this->assertSame(12.0, $pending[0]['sum_value']);

        $flushed = Plugin::schedule()->flushSite(strtotime('2026-12-09 11:00:00 UTC'));
        $this->assertSame(1, $flushed);
        $this->assertCount(1, $this->provider->batches);
        $this->assertSame('2026-12-09 10:05:00', $this->provider->batches[0]['rows'][0]['updated_at']);
        $this->assertSame([], $store->pending());

        // Another search later the same day increments the same bucket and
        // marks it pending again so the next flush sends the updated total.
        $store->record('site_search', ['query' => 'valve', 'zero_result' => 0], 1, 4.0, '2026-12-09', '2026-12-09 12:00:00');
        $reopened = $store->pending();
        $this->assertCount(1, $reopened);
        $this->assertSame(3, $reopened[0]['count']);
        $this->assertSame(16.0, $reopened[0]['sum_value']);
    }

    public function test_same_second_increment_during_flush_is_not_lost(): void
    {
        $store = Plugin::store();
        $store->record('site_search', ['query' => 'pump'], 1, 1.0, '2026-12-09', '2026-12-09 10:00:00');

        $snapshot = $store->pending();
        $this->assertCount(1, $snapshot);
        $this->assertSame(1, $snapshot[0]['count']);

        // A concurrent hit lands in the exact same second while flush is in flight.
        $store->record('site_search', ['query' => 'pump'], 1, 2.0, '2026-12-09', '2026-12-09 10:00:00');

        $marked = $store->markFlushed($snapshot, '2026-12-09 10:00:01');
        $this->assertSame(0, $marked);

        // Row remains pending with the new total so the next flush delivers it.
        $remaining = $store->pending();
        $this->assertCount(1, $remaining);
        $this->assertSame(2, $remaining[0]['count']);
    }

    public function test_caps_daily_cardinality_on_query_path_and_long_metric_names(): void
    {
        $capFilter = static fn (): int => 2;
        add_filter('gds/telemetry/daily_cardinality_cap', $capFilter);

        try {
            $store = Plugin::store();
            $store->record('site_search', ['query' => 'alpha', 'zero_result' => 0], 1, 1.0, '2026-12-09');
            $store->record('site_search', ['query' => 'beta', 'zero_result' => 0], 1, 2.0, '2026-12-09');
            $store->record('site_search', ['query' => 'alpha', 'zero_result' => 0], 1, 3.0, '2026-12-09');
            $store->record('site_search', ['query' => 'gamma', 'zero_result' => 0], 1, 0.0, '2026-12-09');
            $store->record('site_search', ['query' => 'delta', 'zero_result' => 0], 1, 0.0, '2026-12-09');

            // Path-bearing metrics (Gravity Forms) are capped the same way.
            $store->record('form_submission', ['form_id' => 1, 'path' => '/a/'], 1, 0.0, '2026-12-09');
            $store->record('form_submission', ['form_id' => 1, 'path' => '/b/'], 1, 0.0, '2026-12-09');
            $store->record('form_submission', ['form_id' => 1, 'path' => '/c/'], 1, 0.0, '2026-12-09');
            $store->record('form_submission', ['form_id' => 1, 'path' => '/d/'], 1, 0.0, '2026-12-09');

            // Metrics longer than 48 chars still respect the cap after truncation.
            $longMetric = str_repeat('m', 60);
            $store->record($longMetric, ['query' => 'q1'], 1, 0.0, '2026-12-09');
            $store->record($longMetric, ['query' => 'q2'], 1, 0.0, '2026-12-09');
            $store->record($longMetric, ['query' => 'q3'], 1, 0.0, '2026-12-09');

            $pending = $store->pending();
            $bySearch = [];
            $byFormPath = [];
            $byLong = [];
            foreach ($pending as $row) {
                if ($row['metric'] === 'site_search') {
                    $bySearch[(string) $row['dims']['query']] = $row['count'];
                } elseif ($row['metric'] === 'form_submission') {
                    $byFormPath[(string) $row['dims']['path']] = $row['count'];
                } else {
                    $byLong[(string) $row['dims']['query']] = $row['count'];
                }
            }

            ksort($bySearch);
            ksort($byFormPath);
            ksort($byLong);

            $this->assertSame([
                Store::OVERFLOW_VALUE => 2,
                'alpha' => 2,
                'beta' => 1,
            ], $bySearch);

            $this->assertSame([
                '/a/' => 1,
                '/b/' => 1,
                Store::OVERFLOW_VALUE => 2,
            ], $byFormPath);

            $this->assertSame([
                Store::OVERFLOW_VALUE => 1,
                'q1' => 1,
                'q2' => 1,
            ], $byLong);
        } finally {
            remove_filter('gds/telemetry/daily_cardinality_cap', $capFilter);
        }
    }

    public function test_keeps_rows_pending_when_provider_fails_and_prunes_old_rows(): void
    {
        $store = Plugin::store();
        $store->record('site_search', ['query' => 'old-flushed'], 1, 0.0, '2026-11-20', '2026-11-20 10:00:00');
        $store->markFlushed($store->pending(), '2026-11-20 11:00:00');
        $store->record('site_search', ['query' => 'stale-unflushed'], 1, 0.0, '2026-11-10', '2026-11-10 10:00:00');
        $store->record('site_search', ['query' => 'fresh'], 1, 0.0, '2026-12-09', '2026-12-09 10:00:00');

        $this->provider->shouldSucceed = false;
        $flushed = Plugin::schedule()->flushSite(strtotime('2026-12-09 12:00:00 UTC'));
        $this->assertSame(0, $flushed);

        $remaining = $store->pending();
        $this->assertCount(1, $remaining);
        $this->assertSame('fresh', $remaining[0]['dims']['query']);
    }

    public function test_aktio_provider_enforces_https_sends_batch_and_fires_flush_failed(): void
    {
        // Plain HTTP is only allowed for localhost/127.0.0.1.
        $this->assertFalse((new AktioProvider('http://aktio.example/ingest', 'tok'))->isConfigured());
        $this->assertTrue((new AktioProvider('http://localhost:3201/api/ingest', 'tok'))->isConfigured());
        $this->assertTrue((new AktioProvider('https://aktio.example/api/telemetry/ingest', 'tok'))->isConfigured());

        $captured = null;
        $statusCode = 202;
        $httpStub = static function ($preempt, array $args, string $url) use (&$captured, &$statusCode) {
            $captured = ['url' => $url, 'args' => $args];

            return [
                'response' => ['code' => $statusCode, 'message' => $statusCode === 202 ? 'Accepted' : 'Server Error'],
                'body' => '{"ok":true}',
                'headers' => [],
            ];
        };

        $failures = [];
        $failListener = static function ($provider, $response, $rows) use (&$failures): void {
            $failures[] = ['provider' => $provider->name(), 'rows' => count($rows)];
        };

        add_filter('pre_http_request', $httpStub, 10, 3);
        add_action('gds/telemetry/flush_failed', $failListener, 10, 3);

        try {
            $aktio = new AktioProvider('https://aktio.example/api/telemetry/ingest', 'secret-token-123');
            $rows = [[
                'day' => '2026-12-09',
                'metric' => 'agent_search',
                'dim_hash' => md5('{}'),
                'dims' => ['query' => 'heat pump', 'zero_result' => 0],
                'count' => 3,
                'sum_value' => 9.0,
                'updated_at' => '2026-12-09 11:55:00',
            ]];
            $context = [
                'site_url' => 'https://site.example',
                'host' => 'site.example',
                'blog_id' => 1,
                'sent_at' => '2026-12-09T12:00:00+00:00',
            ];

            $this->assertTrue($aktio->send($rows, $context));
            $this->assertNotNull($captured);
            $this->assertSame('Bearer secret-token-123', $captured['args']['headers']['Authorization']);

            $decoded = json_decode((string) $captured['args']['body'], true);
            $this->assertSame(1, $decoded['schema_version']);
            $this->assertSame('2026-12-09 11:55:00', $decoded['rows'][0]['updated_at']);
            $this->assertSame([], $failures);

            // 500 triggers flush_failed and returns false for retry.
            $statusCode = 500;
            $this->assertFalse($aktio->send($rows, $context));
            $this->assertSame([['provider' => 'aktio', 'rows' => 1]], $failures);
        } finally {
            remove_filter('pre_http_request', $httpStub, 10);
            remove_action('gds/telemetry/flush_failed', $failListener, 10);
        }
    }

    public function test_rejects_invalid_day_and_skips_cron_when_unconfigured(): void
    {
        $this->assertFalse(Plugin::store()->record('site_search', ['query' => 'bad'], 1, 0.0, 'not-a-date'));

        $nullFilter = static fn () => new NullProvider;
        add_filter('gds/telemetry/provider', $nullFilter, 20);
        wp_clear_scheduled_hook(Schedule::HOOK);

        try {
            $this->assertFalse(Plugin::isEnabled());
            $this->assertFalse(Plugin::record('site_search', ['query' => 'ignored']));
            Plugin::schedule()->ensure();
            $this->assertFalse(wp_next_scheduled(Schedule::HOOK));
            $this->assertSame([], Plugin::store()->pending());
        } finally {
            remove_filter('gds/telemetry/provider', $nullFilter, 20);
        }
    }
}
