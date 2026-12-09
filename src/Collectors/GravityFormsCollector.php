<?php

namespace GeneroWP\Telemetry\Collectors;

use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Scrub;
use GeneroWP\Telemetry\Site;

/**
 * Records aggregate daily Gravity Forms submission counts (active vs spam)
 * without any form field values or visitor PII.
 *
 * Lets analytics platforms cross-check real server-side form submissions
 * against client-side GA4 / GTM conversion events to detect silent tracking
 * breaks.
 */
final class GravityFormsCollector implements Collector
{
    public const METRIC = 'form_submission';

    public function register(): void
    {
        add_action('gform_after_submission', [$this, 'onAfterSubmission'], 20, 2);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $form
     */
    public function onAfterSubmission(array $entry, array $form): void
    {
        if (! Plugin::isEnabled()) {
            return;
        }

        if (! (bool) apply_filters('gds/telemetry/record_form_submission', true, $entry, $form)) {
            return;
        }

        $formId = (int) ($form['id'] ?? $entry['form_id'] ?? 0);
        if ($formId <= 0) {
            return;
        }

        $title = isset($form['title']) && is_string($form['title']) ? Scrub::label($form['title']) : '';
        $sourceUrl = isset($entry['source_url']) && is_string($entry['source_url']) ? $entry['source_url'] : '';
        $status = (($entry['status'] ?? 'active') === 'spam') ? 'spam' : 'active';

        Plugin::record(
            self::METRIC,
            [
                'form_id' => $formId,
                'form_title' => $title,
                'path' => Scrub::path($sourceUrl),
                'status' => $status,
                'lang' => Site::currentLanguage(),
            ],
            1,
            0.0,
        );
    }
}
