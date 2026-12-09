<?php

namespace GeneroWP\Telemetry\Tests\Support;

use GeneroWP\Telemetry\Plugin;
use GeneroWP\Telemetry\Providers\Provider;
use WP_UnitTestCase;

abstract class TestCase extends WP_UnitTestCase
{
    protected SpyProvider $provider;

    /** @var callable */
    private $providerFilter;

    public function set_up(): void
    {
        parent::set_up();

        $this->provider = new SpyProvider;
        $this->providerFilter = fn (): Provider => $this->provider;
        add_filter('gds/telemetry/provider', $this->providerFilter);

        Plugin::store()->resetCache();
        Plugin::store()->ensureTable();

        global $wpdb;
        $table = Plugin::store()->tableName();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query("TRUNCATE TABLE {$table}");
    }

    public function tear_down(): void
    {
        remove_filter('gds/telemetry/provider', $this->providerFilter);
        unset($_SERVER['HTTP_USER_AGENT']);

        parent::tear_down();
    }

    /**
     * Create a simple Gravity Form and return its ID.
     */
    protected function createForm(string $title = 'Contact us'): int
    {
        $formId = \GFAPI::add_form([
            'title' => $title,
            'fields' => [
                ['id' => 1, 'type' => 'text', 'label' => 'Name'],
            ],
            'confirmations' => [
                'default' => [
                    'id' => 'default',
                    'name' => 'Default Confirmation',
                    'isDefault' => true,
                    'type' => 'message',
                    'message' => 'Thanks',
                ],
            ],
            'notifications' => [],
        ]);

        $this->assertIsInt($formId);

        return $formId;
    }
}
