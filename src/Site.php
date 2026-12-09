<?php

namespace GeneroWP\Telemetry;

final class Site
{
    private const BOT_UA_RE = '/\b(?:bot|crawler|spider|slurp|mediapartners|facebookexternalhit|meta-externalagent|gptbot|claudebot|oai-searchbot|perplexitybot|applebot|amazonbot|bytespider|ahrefsbot|semrushbot|bingpreview|headlesschrome|lighthouse|pingdom|uptimerobot|curl|wget|python-requests|go-http-client|scrapy)\b/i';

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

    public static function isBotRequest(?string $userAgent = null): bool
    {
        $ua = $userAgent ?? (isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '');
        if ($ua === '') {
            return false;
        }

        return preg_match(self::BOT_UA_RE, $ua) === 1;
    }
}
