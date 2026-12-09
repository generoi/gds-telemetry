<?php

namespace GeneroWP\Telemetry\Collectors;

use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Scrub;
use GeneroWP\Telemetry\Site;
use WP_Query;

/**
 * Records aggregate human site-search queries (WordPress core search and
 * Relevanssi), including zero-result searches that GA4 cannot observe.
 */
final class SiteSearchCollector implements Collector
{
    public const METRIC = 'site_search';

    public function register(): void
    {
        add_action('template_redirect', [$this, 'onTemplateRedirect'], 99);
    }

    public function onTemplateRedirect(): void
    {
        try {
            if (! Plugin::isEnabled()) {
                return;
            }

            if (is_admin() || wp_doing_ajax() || wp_is_json_request() || is_feed()) {
                return;
            }

            global $wp_query;
            if (! $wp_query instanceof WP_Query || ! $wp_query->is_search() || $wp_query->is_paged()) {
                return;
            }

            if (Site::isBotRequest()) {
                return;
            }

            $query = Scrub::query(get_search_query(false));
            if ($query === '') {
                return;
            }

            $found = max(0, (int) $wp_query->found_posts);
            $engine = self::detectEngine($wp_query);

            if (! (bool) apply_filters('gds/telemetry/record_site_search', true, $query, $found, $wp_query)) {
                return;
            }

            Plugin::record(
                self::METRIC,
                [
                    'query' => $query,
                    'lang' => Site::currentLanguage(),
                    'zero_result' => $found === 0 ? 1 : 0,
                    'engine' => $engine,
                ],
                1,
                (float) $found,
            );
        } catch (\Throwable) {
            // Telemetry must never break a live page response.
        }
    }

    private static function detectEngine(WP_Query $query): string
    {
        if (function_exists('relevanssi_do_query') && ! empty($query->query_vars['relevanssi'])) {
            return 'relevanssi';
        }

        if (function_exists('relevanssi_do_query') && has_filter('posts_pre_query', 'relevanssi_query') !== false) {
            return 'relevanssi';
        }

        return 'wordpress';
    }
}
