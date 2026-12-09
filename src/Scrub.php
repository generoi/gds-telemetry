<?php

namespace GeneroWP\Telemetry;

/**
 * Pure PII scrubber and dimension normalizer.
 *
 * Ensures no email address, phone number, Finnish personal identity code
 * (henkilötunnus), long numeric ID, UUID, query string or opaque token leaves
 * WordPress in search queries or paths.
 */
final class Scrub
{
    public const MAX_QUERY_LENGTH = 120;

    public const MAX_PATH_LENGTH = 255;

    private const EMAIL_RE = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';

    private const UUID_RE = '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i';

    /** Finnish henkilötunnus (DDMMYY + century sign -/+/A-F/U-Y + 3 digits + check char). */
    private const FI_HETU_RE = '/\b(?:0[1-9]|[12]\d|3[01])(?:0[1-9]|1[0-2])\d{2}[-+a-fu-y]\d{3}[0-9a-y]\b/i';

    private const HEX_TOKEN_RE = '/\b[0-9a-f]{32,}\b/i';

    private const OPAQUE_TOKEN_RE = '/\b(?=[a-z0-9_-]*\d)[a-z0-9_-]{20,}\b/i';

    /**
     * Phone numbers and 7+ digit IDs without matching ISO dates (2026-12-09)
     * or year ranges (2024-2026).
     */
    private const PHONE_RE = '/(?<!\w)(?:\+\d{1,3}[\s.-]?(?:\(?\d{1,4}\)?[\s.-]?){2,}\d{2,}|0\d{1,3}[\s.-]\d{3,4}[\s.-]?\d{3,4})(?!\w)/';

    private const LONG_DIGITS_RE = '/(?<!\w)\d{7,}(?!\w)/';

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
        $clean = (string) preg_replace(self::FI_HETU_RE, '[id]', $clean);
        $clean = (string) preg_replace(self::HEX_TOKEN_RE, '[token]', $clean);
        $clean = (string) preg_replace(self::OPAQUE_TOKEN_RE, '[token]', $clean);
        $clean = (string) preg_replace(self::PHONE_RE, '[id]', $clean);
        $clean = (string) preg_replace(self::LONG_DIGITS_RE, '[id]', $clean);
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
            $decoded = rawurldecode($seg);
            if (
                preg_match(self::OPAQUE_PATH_SEGMENT_RE, $decoded) === 1
                || preg_match(self::EMAIL_RE, $decoded) === 1
            ) {
                return ':token';
            }
            if (
                preg_match(self::LONG_NUMERIC_SEGMENT_RE, $decoded) === 1
                || preg_match(self::FI_HETU_RE, $decoded) === 1
                || preg_match(self::PHONE_RE, $decoded) === 1
                || preg_match(self::LONG_DIGITS_RE, $decoded) === 1
            ) {
                return ':id';
            }

            return $seg;
        }, $segments);

        $normalized = implode('/', $masked);

        return mb_strcut($normalized, 0, self::MAX_PATH_LENGTH, 'UTF-8');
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
