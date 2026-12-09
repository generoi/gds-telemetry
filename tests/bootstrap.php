<?php

/**
 * Integration tests against real WordPress, real Gravity Forms, real gds-llms,
 * and (when GDS_TELEMETRY_REAL_PLUGIN is set via tests/run-plugins.sh) real
 * Relevanssi and Polylang installed in wp-content/plugins/.
 */
$autoload = dirname(__DIR__).'/vendor/autoload.php';

if (! file_exists($autoload)) {
    exit("Run `composer install` first.\n");
}

require_once $autoload;

$wpPhpunit = getenv('WP_PHPUNIT__DIR') ?: dirname(__DIR__).'/vendor/wp-phpunit/wp-phpunit';

require_once $wpPhpunit.'/includes/functions.php';

$realPlugin = (string) (getenv('GDS_TELEMETRY_REAL_PLUGIN') ?: '');

if ($realPlugin === 'polylang' && ! defined('PLL_ADMIN')) {
    define('PLL_ADMIN', true);
}

/**
 * Locate an installed wp-env plugin file by `slug/file.php`.
 */
function gds_telemetry_plugin_file(string $plugin): ?string
{
    $pluginsDir = dirname(__DIR__, 2);
    [$slug, $file] = explode('/', $plugin, 2);

    foreach ([$slug, $slug.'.latest-stable'] as $dir) {
        $path = $pluginsDir.'/'.$dir.'/'.$file;
        if (file_exists($path)) {
            return $path;
        }
    }

    return null;
}

if (
    ! defined('WP_TESTS_CONFIG_FILE_PATH')
    && getenv('WP_PHPUNIT__TESTS_CONFIG') === '/var/www/html/wp-config.php'
    && file_exists('/wordpress-phpunit/wp-tests-config.php')
) {
    define('WP_TESTS_CONFIG_FILE_PATH', '/wordpress-phpunit/wp-tests-config.php');
}

$suppressActivePlugins = static fn (): array => [];
tests_add_filter('pre_option_active_plugins', $suppressActivePlugins, 1);
tests_add_filter('pre_site_option_active_sitewide_plugins', $suppressActivePlugins, 1);
tests_add_filter('plugins_loaded', static function () use ($suppressActivePlugins): void {
    remove_filter('pre_option_active_plugins', $suppressActivePlugins, 1);
    remove_filter('pre_site_option_active_sitewide_plugins', $suppressActivePlugins, 1);
}, 1);

tests_add_filter('muplugins_loaded', function () use ($realPlugin): void {
    $pluginMap = [
        'relevanssi' => ['relevanssi/relevanssi.php'],
        'polylang' => ['polylang-pro/polylang.php', 'polylang/polylang.php'],
    ];

    if ($realPlugin !== '' && isset($pluginMap[$realPlugin])) {
        foreach ($pluginMap[$realPlugin] as $candidate) {
            $path = gds_telemetry_plugin_file($candidate);
            if ($path !== null) {
                require_once $path;

                break;
            }
        }
    }

    require_once dirname(__DIR__).'/vendor/generoi/gravityforms/gravityforms.php';
    require_once dirname(__DIR__).'/vendor/generoi/gds-llms/gds-llms.php';
    require_once dirname(__DIR__).'/gds-telemetry.php';
});

set_error_handler(
    fn (int $level, string $message) => (bool) preg_match('/^Constant WP_(LANG_DIR|MEMORY_LIMIT|MAX_MEMORY_LIMIT) already defined/', $message),
    E_WARNING,
);

require $wpPhpunit.'/includes/bootstrap.php';

restore_error_handler();

GFForms::setup(true);

if ($realPlugin === 'relevanssi' && function_exists('relevanssi_create_database_tables')) {
    relevanssi_create_database_tables(0);
    if (function_exists('relevanssi_install')) {
        relevanssi_install();
    }
}

if ($realPlugin === 'polylang' && function_exists('PLL') && PLL() && isset(PLL()->model)) {
    $model = PLL()->model;
    $languagesFile = gds_telemetry_plugin_file('polylang/settings/languages.php');
    $knownLanguages = $languagesFile ? include $languagesFile : [];

    foreach ([
        ['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'term_group' => 0],
        ['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'term_group' => 1],
    ] as $lang) {
        if ($model->get_language($lang['slug'])) {
            continue;
        }
        $defaults = $knownLanguages[$lang['locale']] ?? [];
        $model->add_language(array_merge($defaults, $lang));
    }

    $model->update_default_lang('en');
    $model->clean_languages_cache();
}
