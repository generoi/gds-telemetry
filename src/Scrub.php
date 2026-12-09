<?php

namespace GeneroWP\Telemetry;

/**
 * Pure PII scrubber and dimension normalizer.
 *
 * Ensures no email address, phone number, long numeric ID, UUID, query string
 * or opaque token leaves WordPress in search queries or paths.
 */
final class Scrub
{
    public const MAX_QUERY_LENGTH = 120;

    public const MAX_PATH_LENGTH = 255;

    private const EMAIL_RE = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';

    private const UUID_RE = '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i';

    private const HEX_TOKEN_RE = '/\b[0-9a-f]{32,}\b/i';

    private const OPAQUE_TOKEN_RE = '/\b(?=[a-z0-9_-]*\d)[a-z0-9_-]{20,}\b/i';

    private const PHONE_OR_LONG_ID_RE = '/(?<!\w)(?:\+?\d[\d\s().-]{6,}\d|\d{7,})(?!\w)/';

    private const OPAQUE_PATH_SEGMENT_RE = '/^(?=[a-z0-9_-]*\d)[a-z0-9_-]{20,}$|^[0-9a-f]{32,}$|^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$|@|%40/i';

    private const LONG_NUMERIC_SEGMENT_RE = '/^\d{6,}$/';

    public static function query(string $raw): string
    {
        $clean = self::collapseWhitespace($raw);
        if ($clean === '') {
            return '';
        }

        $clean = mb_strtolower($clean, 'UTF-8');
        $clean = (string) preg_replace(self::EMAIL_RE, '[email]', $clean);
        $clean = (string) preg_replace(self::UUID_RE, '[id]', $clean);
        $clean = (string) preg_replace(self::HEX_TOKEN_RE, '[token]', $clean);
        $clean = (string) preg_replace(self::OPAQUE_TOKEN_RE, '[token]', $clean);
        $clean = (string) preg_replace(self::PHONE_OR_LONG_ID_RE, '[id]', $clean);
        $clean = self::collapseWhitespace($clean);

        return mb_substr($clean, 0, self::MAX_QUERY_LENGTH, 'UTF-8');
    }

    public static function path(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '/';
        }

        $withoutOrigin = (string) preg_replace('/^[a-z][a-z0-9+.-]*:\/\/[^\/?#]*/i', '', $trimmed);
        $path = explode('?', explode('#', $withoutOrigin, 2)[0], 2)[0];

        if ($path === '') {
            return '/';
        }

        if ($path[0] !== '/') {
            $path = '/'.$path;
        }

        $segments = explode('/', $path);
        $masked = array_map(static function (string $seg): string {
            if ($seg === '') {
                return '';
            }
            if (preg_match(self::OPAQUE_PATH_SEGMENT_RE, $seg) === 1) {
                return ':token';
            }
            if (preg_match(self::LONG_NUMERIC_SEGMENT_RE, $seg) === 1) {
                return ':id';
            }

            return $seg;
        }, $segments);

        $normalized = implode('/', $masked);

        return substr($normalized, 0, self::MAX_PATH_LENGTH);
    }

    public static function label(string $raw, int $maxLength = 120): string
    {
        $clean = self::collapseWhitespace($raw);
        if ($clean === '') {
            return '';
        }

        $clean = (string) preg_replace(self::EMAIL_RE, '[email]', $clean);

        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }

    public static function lang(?string $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        $clean = strtolower(str_replace('_', '-', trim($raw)));
        if (preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,4})?$/', $clean) !== 1) {
            return '';
        }

        return $clean;
    }

    private static function collapseWhitespace(string $value): string
    {
        $stripped = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', $stripped));
    }
}
