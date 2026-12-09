<?php

namespace GeneroWP\Telemetry\Tests\Integration;

use GeneroWP\Telemetry\Collectors\GravityFormsCollector;
use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Tests\Support\TestCase;

/**
 * Exercises GravityFormsCollector against the real `generoi/gravityforms`
 * submission pipeline (`GFAPI::submit_form()`).
 */
class GravityFormsTest extends TestCase
{
    public function test_records_active_and_spam_gravity_forms_submissions(): void
    {
        $formId = $this->createForm('Request a quote');

        // Two real submissions on the same form.
        $first = \GFAPI::submit_form($formId, ['input_1' => 'Jane']);
        unset(\GFFormDisplay::$submission[$formId]);
        $second = \GFAPI::submit_form($formId, ['input_1' => 'John']);
        unset(\GFFormDisplay::$submission[$formId]);

        $this->assertIsArray($first);
        $this->assertTrue($first['is_valid']);
        $this->assertIsArray($second);
        $this->assertTrue($second['is_valid']);

        // One spam submission flagged by Gravity Forms.
        $spam = static fn (): bool => true;
        add_filter('gform_entry_is_spam', $spam, 1000);
        try {
            $spamResult = \GFAPI::submit_form($formId, ['input_1' => 'Bot']);
            unset(\GFFormDisplay::$submission[$formId]);
            $this->assertIsArray($spamResult);
            $this->assertTrue($spamResult['is_valid']);
        } finally {
            remove_filter('gform_entry_is_spam', $spam, 1000);
        }

        // Direct API imports (`GFAPI::add_entry`) must NOT be counted as website
        // submissions.
        $imported = \GFAPI::add_entry(['form_id' => $formId, '1' => 'Imported']);
        $this->assertIsInt($imported);

        $pending = Plugin::store()->pending();
        $this->assertCount(2, $pending);

        $byStatus = [];
        foreach ($pending as $row) {
            $this->assertSame(GravityFormsCollector::METRIC, $row['metric']);
            $this->assertSame($formId, $row['dims']['form_id']);
            $this->assertSame('Request a quote', $row['dims']['form_title']);
            $byStatus[(string) $row['dims']['status']] = $row;
        }

        $this->assertSame(2, $byStatus['active']['count']);
        $this->assertSame(1, $byStatus['spam']['count']);
    }

    public function test_strips_query_strings_and_tokens_from_source_url(): void
    {
        $formId = $this->createForm('Newsletter');

        $sourceFilter = static fn (array $entry): array => array_merge($entry, [
            'source_url' => 'https://example.com/orders/987654321/thanks?email=jane@example.com&utm_source=ads',
        ]);
        add_filter('gform_entry_post_save', $sourceFilter, 10);

        try {
            \GFAPI::submit_form($formId, ['input_1' => 'Jane']);
            unset(\GFFormDisplay::$submission[$formId]);
        } finally {
            remove_filter('gform_entry_post_save', $sourceFilter, 10);
        }

        $pending = Plugin::store()->pending();
        $this->assertCount(1, $pending);
        $this->assertSame('/orders/:id/thanks', $pending[0]['dims']['path']);
    }
}
