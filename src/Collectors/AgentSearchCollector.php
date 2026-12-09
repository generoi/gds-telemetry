<?php

namespace GeneroWP\Telemetry\Collectors;

use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Scrub;
use GeneroWP\Telemetry\Site;

/**
 * Records aggregate AI agent search queries from `gds-llms` (`/.well-known/search`)
 * via the `gds/llms/search_handled` action.
 */
final class AgentSearchCollector implements Collector
{
    public const METRIC = 'agent_search';

    public function register(): void
    {
        add_action('gds/llms/search_handled', [$this, 'onSearchHandled'], 10, 3);
    }

    public function onSearchHandled(mixed $result, mixed $provider = null, mixed $params = []): void
    {
        try {
            if (! is_array($result) || ! Plugin::isEnabled()) {
                return;
            }

            $providerObj = is_object($provider) ? $provider : null;
            $paramsArr = is_array($params) ? $params : [];

            if (! (bool) apply_filters('gds/telemetry/record_agent_search', true, $result, $providerObj, $paramsArr)) {
                return;
            }

            $status = isset($result['status']) && is_int($result['status']) ? $result['status'] : 0;
            $request = isset($result['request']) && is_object($result['request']) ? $result['request'] : null;

            $rawQuery = '';
            if ($request !== null && isset($request->query) && is_string($request->query)) {
                $rawQuery = $request->query;
            }

            $rawLang = null;
            if ($request !== null && isset($request->filters) && is_array($request->filters)) {
                $filterLang = $request->filters['lang'] ?? null;
                if (is_string($filterLang)) {
                    $rawLang = $filterLang;
                }
            }

            $total = isset($result['total']) && is_int($result['total']) ? $result['total'] : null;
            $zeroResult = ($status === 200 && $total === 0) ? 1 : 0;

            Plugin::record(
                self::METRIC,
                [
                    'query' => Scrub::query($rawQuery),
                    'lang' => $rawLang !== null ? Scrub::lang($rawLang) : Site::currentLanguage(),
                    'status' => $status,
                    'zero_result' => $zeroResult,
                    'provider' => self::providerSlug($providerObj),
                ],
                1,
                (float) max(0, $total ?? 0),
            );
        } catch (\Throwable) {
            // Telemetry must never break a live search response.
        }
    }

    private static function providerSlug(?object $provider): string
    {
        if ($provider === null) {
            return 'unknown';
        }

        $short = (string) preg_replace('/^.*\\\\/', '', $provider::class);
        $slug = strtolower((string) preg_replace('/Provider$/i', '', $short));

        return $slug !== '' ? $slug : 'unknown';
    }
}
