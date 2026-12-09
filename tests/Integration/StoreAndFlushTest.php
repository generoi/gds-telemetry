<?php

namespace GeneroWP\Telemetry\Tests\Integration;

use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Providers\AktioProvider;
use GeneroWP\Telemetry\Providers\NullProvider;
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
        $this->assertSame([], $store->pending());

        // Another search later the same day increments the same bucket and
        // marks it pending again so the next flush sends the updated total.
        $store->record('site_search', ['query' => 'valve', 'zero_result' => 0], 1, 4.0, '2026-12-09', '2026-12-09 12:00:00');
        $reopened = $store->pending();
        $this->assertCount(1, $reopened);
        $this->assertSame(3, $reopened[0]['count']);
        $this->assertSame(16.0, $reopened[0]['sum_value']);
    }

    public function test_caps_daily_query_cardinality_into_other_bucket(): void
    {
        $capFilter = static fn (): int => 2;
        add_filter('gds/telemetry/daily_cardinality_cap', $capFilter);

        try {
            $store = Plugin::store();
            $store->record('site_search', ['query' => 'alpha', 'zero_result' => 0], 1, 1.0, '2026-12-09');
            $store->record('site_search', ['query' => 'beta', 'zero_result' => 0], 1, 2.0, '2026-12-09');
            // Existing bucket still increments cleanly.
            $store->record('site_search', ['query' => 'alpha', 'zero_result' => 0], 1, 3.0, '2026-12-09');
            // Distinct queries beyond the cap roll up into `:other`.
            $store->record('site_search', ['query' => 'gamma', 'zero_result' => 0], 1, 0.0, '2026-12-09');
            $store->record('site_search', ['query' => 'delta', 'zero_result' => 0], 1, 0.0, '2026-12-09');

            $pending = $store->pending();
            $byQuery = [];
            foreach ($pending as $row) {
                $byQuery[(string) $row['dims']['query']] = $row['count'];
            }

            ksort($byQuery);

            $this->assertSame([
                Store::OVERFLOW_QUERY => 2,
                'alpha' => 2,
                'beta' => 1,
            ], $byQuery);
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

        // Fresh row remains pending for retry while old rows were pruned.
        $remaining = $store->pending();
        $this->assertCount(1, $remaining);
        $this->assertSame('fresh', $remaining[0]['dims']['query']);
    }

    public function test_aktio_provider_sends_authenticated_json_batch(): void
    {
        $captured = null;
        $httpStub = static function ($preempt, array $args, string $url) use (&$captured) {
            $captured = ['url' => $url, 'args' => $args];

            return [
                'response' => ['code' => 202, 'message' => 'Accepted'],
                'body' => '{"ok":true}',
                'headers' => [],
            ];
        };
        add_filter('pre_http_request', $httpStub, 10, 3);

        try {
            $aktio = new AktioProvider('https://aktio.example/api/telemetry/ingest', 'secret-token-123');
            $this->assertTrue($aktio->isConfigured());

            $ok = $aktio->send(
                [[
                    'day' => '2026-12-09',
                    'metric' => 'agent_search',
                    'dim_hash' => md5('{}'),
                    'dims' => ['query' => 'heat pump', 'zero_result' => 0],
                    'count' => 3,
                    'sum_value' => 9.0,
                ]],
                [
                    'site_url' => 'https://site.example',
                    'host' => 'site.example',
                    'blog_id' => 1,
                    'sent_at' => '2026-12-09T12:00:00+00:00',
                ],
            );

            $this->assertTrue($ok);
            $this->assertNotNull($captured);
            $this->assertSame('https://aktio.example/api/telemetry/ingest', $captured['url']);
            $this->assertSame('Bearer secret-token-123', $captured['args']['headers']['Authorization']);

            $decoded = json_decode((string) $captured['args']['body'], true);
            $this->assertSame(1, $decoded['schema_version']);
            $this->assertSame('site.example', $decoded['host']);
            $this->assertCount(1, $decoded['rows']);
            $this->assertSame('heat pump', $decoded['rows'][0]['dims']['query']);
        } finally {
            remove_filter('pre_http_request', $httpStub, 10);
        }
    }

    public function test_does_not_record_when_provider_is_unconfigured(): void
    {
        $nullFilter = static fn () => new NullProvider;
        add_filter('gds/telemetry/provider', $nullFilter, 20);

        try {
            $this->assertFalse(Plugin::isEnabled());
            $this->assertFalse(Plugin::record('site_search', ['query' => 'ignored']));
            $this->assertSame([], Plugin::store()->pending());
        } finally {
            remove_filter('gds/telemetry/provider', $nullFilter, 20);
        }
    }
}
