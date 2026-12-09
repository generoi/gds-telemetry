<?php

namespace GeneroWP\Telemetry\Tests\Integration;

use GeneroWP\Telemetry\Scrub;
use WP_UnitTestCase;

class ScrubTest extends WP_UnitTestCase
{
    public function test_scrubs_pii_from_queries_while_preserving_dates(): void
    {
        $this->assertSame('contact [email]', Scrub::query('  Contact  Jane.Doe@Example.COM '));
        $this->assertSame('order [id]', Scrub::query('order 123456789'));
        $this->assertSame('call [id]', Scrub::query('call +358 40 123 4567'));
        $this->assertSame('call [id]', Scrub::query('call 040 123 4567'));
        // Finnish personal identity codes (henkilötunnus) across century signs.
        $this->assertSame('hetu [id]', Scrub::query('hetu 131052-308T'));
        $this->assertSame('hetu [id]', Scrub::query('hetu 010203A123B'));
        $this->assertSame(
            'ref [id]',
            Scrub::query('ref 550e8400-e29b-41d4-a716-446655440000')
        );
        $this->assertSame(
            'token [token]',
            Scrub::query('token a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6')
        );
        // Short numbers, ISO dates and year ranges stay readable.
        $this->assertSame('heat pump 2026', Scrub::query('Heat Pump 2026'));
        $this->assertSame('report 2024-2026', Scrub::query('Report 2024-2026'));
        $this->assertSame('release 2026-12-09', Scrub::query('Release 2026-12-09'));
        // Nordic characters lowercase cleanly.
        $this->assertSame('lämpöpumppu ähtäri', Scrub::query('Lämpöpumppu Ähtäri'));
    }

    public function test_truncates_long_queries(): void
    {
        $long = trim(str_repeat('pump ', 40));
        $this->assertSame(Scrub::MAX_QUERY_LENGTH, mb_strlen(Scrub::query($long), 'UTF-8'));
    }

    public function test_normalizes_and_masks_paths_including_encoded_pii(): void
    {
        $this->assertSame(
            '/contact/',
            Scrub::path('https://example.com/contact/?utm_source=google&email=a@b.com#form')
        );
        $this->assertSame(
            '/orders/:id/receipt',
            Scrub::path('https://example.com/orders/987654321/receipt')
        );
        $this->assertSame(
            '/reset/:token',
            Scrub::path('/reset/a1b2c3d4e5f6g7h8i9j0k1')
        );
        $this->assertSame(
            '/unsubscribe/:token',
            Scrub::path('/unsubscribe/jane%40example.com')
        );
        $this->assertSame(
            '/thanks/:id',
            Scrub::path('/thanks/%2B358401234567')
        );
        $this->assertSame(
            '/thanks/:id',
            Scrub::path('/thanks/jane-0401234567')
        );
        $this->assertSame(
            '/lookup/:id',
            Scrub::path('/lookup/131052-308T')
        );
        $this->assertSame('/', Scrub::path(''));
    }

    public function test_validates_language_codes(): void
    {
        $this->assertSame('fi', Scrub::lang('FI'));
        $this->assertSame('en-gb', Scrub::lang('en_GB'));
        $this->assertSame('', Scrub::lang('invalid language!'));
        $this->assertSame('', Scrub::lang(null));
    }
}
