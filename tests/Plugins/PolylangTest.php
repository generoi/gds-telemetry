<?php

namespace GeneroWP\Telemetry\Tests\Plugins;

use GeneroWP\Llms\Search\Endpoint as LlmsSearch;
use GeneroWP\Telemetry\Collectors\AgentSearchCollector;
use GeneroWP\Telemetry\Collectors\GravityFormsCollector;
use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Site;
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

    public function test_tags_agent_search_and_form_submission_with_real_polylang_language(): void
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

        $this->assertSame('fi', Site::postLanguage($fiPost));
        $this->assertSame('en', Site::postLanguage($enPost));

        (new LlmsSearch)->handle(['q' => 'Pump guide', 'lang' => 'fi']);

        // Form submitted on the Finnish post resolves `fi` from source_url even
        // when global Polylang current language isn't set (e.g. AJAX/REST).
        $formId = $this->createForm('Yhteydenotto');
        $fiUrl = get_permalink($fiPost);
        $sourceFilter = static fn (array $entry): array => array_merge($entry, ['source_url' => $fiUrl]);
        add_filter('gform_entry_post_save', $sourceFilter, 10);

        try {
            \GFAPI::submit_form($formId, ['input_1' => 'Matti']);
            unset(\GFFormDisplay::$submission[$formId]);
        } finally {
            remove_filter('gform_entry_post_save', $sourceFilter, 10);
        }

        $pending = Plugin::store()->pending();
        $this->assertCount(2, $pending);

        $byMetric = [];
        foreach ($pending as $row) {
            $byMetric[$row['metric']] = $row;
        }

        $this->assertSame('fi', $byMetric[AgentSearchCollector::METRIC]['dims']['lang']);
        $this->assertSame(1, $byMetric[AgentSearchCollector::METRIC]['count']);
        $this->assertSame(1.0, $byMetric[AgentSearchCollector::METRIC]['sum_value']);
        $this->assertSame(0, $byMetric[AgentSearchCollector::METRIC]['dims']['zero_result']);

        $this->assertSame('fi', $byMetric[GravityFormsCollector::METRIC]['dims']['lang']);
        $this->assertSame(1, $byMetric[GravityFormsCollector::METRIC]['count']);
    }
}
