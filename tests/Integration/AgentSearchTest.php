<?php

namespace GeneroWP\Telemetry\Tests\Integration;

use GeneroWP\Llms\Search\Endpoint as LlmsSearch;
use GeneroWP\Telemetry\Collectors\AgentSearchCollector;
use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Tests\Support\TestCase;

/**
 * Exercises AgentSearchCollector against the real `generoi/gds-llms` search
 * endpoint (`/.well-known/search` -> `gds/llms/search_handled`).
 */
class AgentSearchTest extends TestCase
{
    public function test_records_real_gds_llms_search_hits_zero_results_and_400(): void
    {
        self::factory()->post->create([
            'post_type' => 'post',
            'post_title' => 'Industrial Heat Pump',
            'post_content' => 'Nordic industrial heat pump guide.',
        ]);

        $search = new LlmsSearch;
        $search->handle(['q' => 'Heat Pump']);
        $search->handle(['q' => 'heat pump']);
        $search->handle(['q' => 'nonexistent-xyzzy-term']);
        $search->handle(['q' => 'contact jane@example.com']);
        $search->handle(['page' => 'nope']);

        $pending = Plugin::store()->pending();
        $this->assertCount(4, $pending);

        $byKey = [];
        foreach ($pending as $row) {
            $this->assertSame(AgentSearchCollector::METRIC, $row['metric']);
            $key = $row['dims']['status'].':'.$row['dims']['query'];
            $byKey[$key] = $row;
        }

        // Case-insensitive aggregation on matching search.
        $this->assertSame(2, $byKey['200:heat pump']['count']);
        $this->assertSame(2.0, $byKey['200:heat pump']['sum_value']);
        $this->assertSame(0, $byKey['200:heat pump']['dims']['zero_result']);
        $this->assertSame('wordpress', $byKey['200:heat pump']['dims']['provider']);

        // Zero-result search flagged accurately.
        $this->assertSame(1, $byKey['200:nonexistent-xyzzy-term']['count']);
        $this->assertSame(0.0, $byKey['200:nonexistent-xyzzy-term']['sum_value']);
        $this->assertSame(1, $byKey['200:nonexistent-xyzzy-term']['dims']['zero_result']);

        // PII scrubbed before storing.
        $this->assertArrayHasKey('200:contact [email]', $byKey);

        // 400 invalid request recorded without query.
        $this->assertSame(1, $byKey['400:']['count']);
        $this->assertSame(0, $byKey['400:']['dims']['zero_result']);
    }

    public function test_records_counts_on_external_object_cache_hit(): void
    {
        $wasExternal = wp_using_ext_object_cache(true);

        try {
            self::factory()->post->create([
                'post_type' => 'post',
                'post_title' => 'Cached Calibration Spec',
            ]);

            $search = new LlmsSearch;
            $first = $search->handle(['q' => 'Calibration Spec']);
            $second = $search->handle(['q' => 'Calibration Spec']);

            $this->assertFalse($first['cached']);
            $this->assertTrue($second['cached']);

            $pending = Plugin::store()->pending();
            $this->assertCount(1, $pending);
            $this->assertSame(2, $pending[0]['count']);
            $this->assertSame(2.0, $pending[0]['sum_value']);
            $this->assertSame(0, $pending[0]['dims']['zero_result']);
        } finally {
            wp_using_ext_object_cache($wasExternal);
        }
    }
}
