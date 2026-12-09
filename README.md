# GDS Telemetry

Privacy-safe, aggregate marketing & AI telemetry for WordPress sites — capturing what origin WordPress knows and GA4 / CDN free plans lose (AI agent search queries, human site-search queries with zero-result counts, and server-side Gravity Forms submission counts), flushed hourly in a single batch to a pluggable provider (Aktio out of the box).

```sh
composer require generoi/gds-telemetry
```

## Design

- **Zero overhead when unconfigured:** if no provider is configured (no env vars / no `gds/telemetry/provider` filter), nothing writes to the database and no table is created.
- **No Redis required, no `wp_options` bloat:** aggregates into one tiny `{prefix}gds_telemetry_daily` table (UTC day boundaries, matching Aktio/Cloudflare daily partitions) with a 500-row/day cap per metric (rolling overflow `query` or `path` dimensions into `:other`).
- **Idempotent hourly batch flush:** WP-Cron (`gds_telemetry_flush`, only scheduled when configured) acquires a MySQL advisory lock (`GET_LOCK`), sends pending daily totals once per hour in batches of 500 (visiting every sub-site in the current network on multisite, aborting early if the shared endpoint is down), and prunes old rows automatically. Re-incremented buckets reset `flushed_at = NULL` and include `updated_at` so receivers can safely upsert by `(day, metric, dim_hash)`.
- **Privacy by construction:** aggregate counts only — no visitor IPs, no user IDs, no form field values. Search queries and paths scrub emails, phone numbers, Finnish personal IDs (HETU), UUIDs, long numeric IDs, query strings, and opaque tokens before storage.
- **Page-cache note:** `SiteSearchCollector` runs on `template_redirect`, so `/?s=` requests served from a full-page cache bypass WordPress and are not counted (most Kinsta/Bedrock setups bypass page cache on `?s=` queries).

## Collectors

| Collector | Metric | Hook | Dimensions |
|---|---|---|---|
| `AgentSearchCollector` | `agent_search` | `gds/llms/search_handled` (`gds-llms`) | `query`, `lang`, `status`, `zero_result`, `provider` (`sum_value` = total matches) |
| `SiteSearchCollector` | `site_search` | `template_redirect` (WP core & Relevanssi, skips bots & pagination) | `query`, `lang`, `zero_result`, `engine` (`sum_value` = `found_posts`) |
| `GravityFormsCollector` | `form_submission` | `gform_after_submission` (Gravity Forms) | `form_id`, `form_title`, `path`, `status` (`active`/`spam`), `lang` |

## Configuration (Aktio provider)

Set via Bedrock `.env` / constants or filters:

```env
GDS_TELEMETRY_AKTIO_ENDPOINT="https://aktio.example/api/telemetry/ingest"
GDS_TELEMETRY_AKTIO_TOKEN="..."
```

## Filters & Actions

| Hook | Type | Purpose |
|---|---|---|
| `gds/telemetry/provider` | Filter | Replace or wrap the `Provider` instance (default: `AktioProvider` when configured, else `NullProvider`). |
| `gds/telemetry/collectors` | Filter | Add or remove `Collector` instances before boot. |
| `gds/telemetry/enabled` | Filter | Override whether recording is active. |
| `gds/telemetry/aktio_endpoint` | Filter | Override Aktio ingest URL. |
| `gds/telemetry/aktio_token` | Filter | Override Aktio Bearer token. |
| `gds/telemetry/aktio_http_args` | Filter | Customize `wp_remote_post()` arguments. |
| `gds/telemetry/daily_cardinality_cap` | Filter | Max distinct daily query keys per metric (default `500`). |
| `gds/telemetry/retention_days` | Filter | Days to keep flushed rows (default `7`). |
| `gds/telemetry/record_agent_search` | Filter | Return `false` to skip recording a specific `gds-llms` search. |
| `gds/telemetry/record_site_search` | Filter | Return `false` to skip recording a specific human site search. |
| `gds/telemetry/record_form_submission` | Filter | Return `false` to skip recording a specific Gravity Forms submission. |
| `gds/telemetry/flush_failed` | Action | Fires when a provider rejects or errors on a flush batch (`$provider, $response, $rows`). |

## Development & Tests

Tests run against real WordPress, real Gravity Forms, real `gds-llms`, and real Relevanssi inside `wp-env`:

```sh
composer install
pnpm install
composer lint
composer stan
pnpm run env:start
pnpm run test:php
pnpm run test:plugins
```
