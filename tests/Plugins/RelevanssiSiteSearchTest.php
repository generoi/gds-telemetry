<?php

namespace GeneroWP\Telemetry\Tests\Plugins;

use GeneroWP\Telemetry\Collectors\SiteSearchCollector;
use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Tests\Support\TestCase;

/**
 * Isolated real-plugin integration test against the actual Relevanssi plugin
 * installed in wp-env (run via `tests/run-plugins.sh`).
 */
class RelevanssiSiteSearchTest extends TestCase
{
    public function set_up(): void
    {
        parent::set_up();

        if (! function_exists('relevanssi_do_query')) {
            $this->markTestSkipped('Relevanssi is not loaded (run via tests/run-plugins.sh).');
        }

        if (function_exists('relevanssi_create_database_tables')) {
            relevanssi_create_database_tables(0);
        }
    }

    public function test_records_relevanssi_engine_and_accurate_result_counts(): void
    {
        $postId = self::factory()->post->create([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Pressure Calibrator Manual',
            'post_content' => 'High-accuracy handheld pressure calibrator documentation.',
        ]);

        if (function_exists('relevanssi_index_doc')) {
            relevanssi_index_doc($postId, true, [], true);
        }

        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

        $this->go_to('/?s=Calibrator');
        do_action('template_redirect');

        $this->go_to('/?s=nonexistent-relevanssi-query-xyz');
        do_action('template_redirect');

        $pending = Plugin::store()->pending();
        $this->assertCount(2, $pending);

        $byQuery = [];
        foreach ($pending as $row) {
            $this->assertSame(SiteSearchCollector::METRIC, $row['metric']);
            $this->assertSame('relevanssi', $row['dims']['engine']);
            $byQuery[(string) $row['dims']['query']] = $row;
        }

        $this->assertSame(1, $byQuery['calibrator']['count']);
        $this->assertSame(1.0, $byQuery['calibrator']['sum_value']);
        $this->assertSame(0, $byQuery['calibrator']['dims']['zero_result']);

        $this->assertSame(1, $byQuery['nonexistent-relevanssi-query-xyz']['count']);
        $this->assertSame(0.0, $byQuery['nonexistent-relevanssi-query-xyz']['sum_value']);
        $this->assertSame(1, $byQuery['nonexistent-relevanssi-query-xyz']['dims']['zero_result']);
    }
}
