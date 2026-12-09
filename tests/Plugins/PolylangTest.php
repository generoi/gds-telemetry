<?php

namespace GeneroWP\Telemetry\Tests\Plugins;

use GeneroWP\Llms\Search\Endpoint as LlmsSearch;
use GeneroWP\Telemetry\Collectors\AgentSearchCollector;
use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Tests\Support\TestCase;

/**
 * Isolated real-plugin integration test against the actual Polylang plugin
 * installed in wp-env (run via `tests/run-plugins.sh`).
 */
class PolylangTest extends TestCase
{
    public function set_up(): void
    {
        parent::set_up();

        if (! function_exists('PLL') || ! function_exists('pll_set_post_language')) {
            $this->markTestSkipped('Polylang is not loaded (run via tests/run-plugins.sh).');
        }

        // wp-phpunit 7.2+ resets terms in set_up_before_class(); ensure our
        // test languages exist before running the search.
        $model = PLL()->model;
        $languagesFile = gds_telemetry_plugin_file('polylang/settings/languages.php');
        $knownLanguages = $languagesFile ? include $languagesFile : [];

        foreach ([
            ['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'term_group' => 0],
            ['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'term_group' => 1],
        ] as $lang) {
            if ($model->get_language($lang['slug'])) {
                continue;
            }
            $defaults = $knownLanguages[$lang['locale']] ?? [];
            $model->add_language(array_merge($defaults, $lang));
        }

        $model->update_default_lang('en');
        $model->clean_languages_cache();
    }

    public function test_tags_agent_search_with_real_polylang_language(): void
    {
        $enPost = self::factory()->post->create([
            'post_title' => 'Water Pump Guide',
            'post_content' => 'Pump guide in English.',
        ]);
        $fiPost = self::factory()->post->create([
            'post_title' => 'Vesipumppu Opas',
            'post_content' => 'Pump guide in Finnish.',
        ]);

        pll_set_post_language($enPost, 'en');
        pll_set_post_language($fiPost, 'fi');
        pll_save_post_translations(['en' => $enPost, 'fi' => $fiPost]);

        (new LlmsSearch)->handle(['q' => 'Pump guide', 'lang' => 'fi']);

        $pending = Plugin::store()->pending();
        $this->assertCount(1, $pending);
        $this->assertSame(AgentSearchCollector::METRIC, $pending[0]['metric']);
        $this->assertSame('fi', $pending[0]['dims']['lang']);
        $this->assertSame(1, $pending[0]['count']);
        $this->assertSame(1.0, $pending[0]['sum_value']);
        $this->assertSame(0, $pending[0]['dims']['zero_result']);
    }
}
