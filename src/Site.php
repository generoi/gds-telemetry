<?php

namespace GeneroWP\Telemetry;

final class Site
{
    /**
     * Substring match for automated crawlers/monitors/HTTP clients so human
     * `/?s=` site search is not polluted by bot probes.
     */
    private const BOT_UA_RE = '/(?:bot|crawl|spider|slurp|mediapartners|facebookexternalhit|meta-externalagent|bingpreview|headlesschrome|lighthouse|pingdom|uptimerobot|curl\/|wget\/|python-requests|go-http-client|scrapy)/i';

    public static function siteUrl(): string
    {
        return untrailingslashit(home_url('/'));
    }

    public static function host(): string
    {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    public static function currentLanguage(): string
    {
        if (function_exists('pll_current_language')) {
            $lang = pll_current_language('slug');
            if (is_string($lang) && $lang !== '') {
                return Scrub::lang($lang);
            }
        }

        $wpml = apply_filters('wpml_current_language', null);
        if (is_string($wpml) && $wpml !== '' && $wpml !== 'all') {
            return Scrub::lang($wpml);
        }

        return '';
    }

    public static function postLanguage(int $postId): string
    {
        if ($postId <= 0) {
            return '';
        }

        if (function_exists('pll_get_post_language')) {
            $lang = pll_get_post_language($postId, 'slug');
            if (is_string($lang) && $lang !== '') {
                return Scrub::lang($lang);
            }
        }

        return '';
    }

    /**
     * Empty User-Agent headers and known crawler signatures are treated as bots
     * for human site-search attribution.
     */
    public static function isBotRequest(?string $userAgent = null): bool
    {
        $ua = $userAgent ?? (isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '');
        $trimmed = trim($ua);
        if ($trimmed === '') {
            return true;
        }

        return preg_match(self::BOT_UA_RE, $trimmed) === 1;
    }
}
