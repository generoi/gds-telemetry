<?php

namespace GeneroWP\Telemetry\Providers;

use GeneroWP\Telemetry\Config;

/**
 * Delivers batched daily aggregate telemetry rows to an Aktio ingest endpoint.
 */
final class AktioProvider implements Provider
{
    public const SCHEMA_VERSION = 1;

    private ?string $endpoint;

    private ?string $token;

    public function __construct(?string $endpoint = null, ?string $token = null)
    {
        $this->endpoint = $endpoint;
        $this->token = $token;
    }

    public function name(): string
    {
        return 'aktio';
    }

    public function isConfigured(): bool
    {
        $endpoint = $this->endpoint();
        $token = $this->token();

        if ($endpoint === '' || $token === '') {
            return false;
        }

        if (preg_match('#^https://#i', $endpoint) === 1) {
            return true;
        }

        return preg_match('#^http://(?:localhost|127\.0\.0\.1)(?::\d+)?/#i', $endpoint) === 1;
    }

    public function send(array $rows, array $context): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        if ($rows === []) {
            return true;
        }

        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => Config::VERSION,
            'site_url' => $context['site_url'],
            'host' => $context['host'],
            'blog_id' => $context['blog_id'],
            'sent_at' => $context['sent_at'],
            'rows' => $rows,
        ];

        $body = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($body)) {
            return false;
        }

        $args = [
            'timeout' => 10,
            'redirection' => 0,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'Authorization' => 'Bearer '.$this->token(),
                'X-GDS-Telemetry-Version' => (string) self::SCHEMA_VERSION,
            ],
            'body' => $body,
        ];

        /**
         * Filter wp_remote_post arguments before delivering a telemetry batch.
         *
         * @param  array<string, mixed>  $args
         * @param  array<string, mixed>  $payload
         */
        $args = apply_filters('gds/telemetry/aktio_http_args', $args, $payload);

        $response = wp_remote_post($this->endpoint(), $args);
        if (is_wp_error($response)) {
            do_action('gds/telemetry/flush_failed', $this, $response, $rows);

            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            return true;
        }

        do_action('gds/telemetry/flush_failed', $this, $response, $rows);

        return false;
    }

    private function endpoint(): string
    {
        return $this->endpoint !== null ? trim($this->endpoint) : Config::aktioEndpoint();
    }

    private function token(): string
    {
        return $this->token !== null ? trim($this->token) : Config::aktioToken();
    }
}
