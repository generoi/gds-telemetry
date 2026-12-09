<?php

/*
Plugin Name:  GDS Telemetry
Plugin URI:   https://github.com/generoi/gds-telemetry
Description:  Privacy-safe aggregate telemetry for WordPress sites (AI agent search, site search, Gravity Forms counts) with pluggable providers
Version:      0.1.1
Author:       Genero
Author URI:   https://genero.fi/
License:      MIT
*/

use GeneroWP\Telemetry\Plugin;

if (! defined('ABSPATH')) {
    exit;
}

if (file_exists(__DIR__.'/vendor/autoload.php')) {
    require_once __DIR__.'/vendor/autoload.php';
}

// Defer boot to `plugins_loaded` so regular plugins and themes can hook
// `gds/telemetry/collectors` and `gds/telemetry/provider` before registration.
if (did_action('plugins_loaded')) {
    Plugin::boot();
} else {
    add_action('plugins_loaded', [Plugin::class, 'boot']);
}
