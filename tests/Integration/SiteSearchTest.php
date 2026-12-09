<?php

namespace GeneroWP\Telemetry\Tests\Integration;

use GeneroWP\Telemetry\Collectors\SiteSearchCollector;
use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Site;
use GeneroWP\Telemetry\Tests\Support\TestCase;

/**
 * Exercises SiteSearchCollector against real WordPress front-end search queries.
 */
class SiteSearchTest extends TestCase
{
    public function test_records_wordpress_site_searches_with_hit_and_zero_counts(): void
    {
        self::factory()->post->create([
            'post_type' => 'post',
            'post_title' => 'Calibration Software Guide',
            'post_content' => 'Complete industrial calibration software overview.',
        ]);

        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)';

        $this->go_to('/?s=Calibration');
        do_action('template_redirect');

        $this->go_to('/?s=calibration');
        do_action('template_redirect');

        $this->go_to('/?s=definitely-not-found-xyz');
        do_action('template_redirect');

        // Paged search results (page 2) must not double-count the same search.
        $this->go_to('/?s=Calibration&paged=2');
        do_action('template_redirect');

        // Major crawlers and empty User-Agents are skipped on human site search.
        foreach ([
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)',
            'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)',
            'DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)',
            'Mozilla/5.0 (compatible; GPTBot/1.0)',
            '',
        ] as $botUa) {
            $this->assertTrue(Site::isBotRequest($botUa), "Expected bot UA: {$botUa}");
            $_SERVER['HTTP_USER_AGENT'] = $botUa;
            $this->go_to('/?s=Calibration');
            do_action('template_redirect');
        }

        $pending = Plugin::store()->pending();
        $this->assertCount(2, $pending);

        $byQuery = [];
        foreach ($pending as $row) {
            $this->assertSame(SiteSearchCollector::METRIC, $row['metric']);
            $this->assertSame('wordpress', $row['dims']['engine']);
            $byQuery[(string) $row['dims']['query']] = $row;
        }

        $this->assertSame(2, $byQuery['calibration']['count']);
        $this->assertSame(2.0, $byQuery['calibration']['sum_value']);
        $this->assertSame(0, $byQuery['calibration']['dims']['zero_result']);

        $this->assertSame(1, $byQuery['definitely-not-found-xyz']['count']);
        $this->assertSame(0.0, $byQuery['definitely-not-found-xyz']['sum_value']);
        $this->assertSame(1, $byQuery['definitely-not-found-xyz']['dims']['zero_result']);
    }

    public function test_scrubs_pii_in_human_site_search_queries(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

        $this->go_to('/?s='.rawurlencode('invoice jane@example.com 987654321 131052-308T'));
        do_action('template_redirect');

        $pending = Plugin::store()->pending();
        $this->assertCount(1, $pending);
        $this->assertSame('invoice [email] [id] [id]', $pending[0]['dims']['query']);
    }
}
