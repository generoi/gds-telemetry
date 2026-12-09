#!/usr/bin/env bash
set -euo pipefail

# Runs each real-plugin integration test in its own isolated PHPUnit process
# inside wp-env, mirroring gds-llms's tests/run-plugins.sh.

run_plugin() {
  local slug="$1"
  local test_file="$2"
  echo "==> Running ${test_file} with real plugin: ${slug}"
  pnpm exec wp-env run tests-cli --env-cwd=wp-content/plugins/gds-telemetry \
    env GDS_TELEMETRY_REAL_PLUGIN="${slug}" \
    php -d memory_limit=1024M vendor/bin/phpunit "${test_file}"
}

run_plugin relevanssi tests/Plugins/RelevanssiSiteSearchTest.php
run_plugin polylang tests/Plugins/PolylangTest.php
