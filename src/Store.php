<?php

namespace GeneroWP\Telemetry;

/**
 * Daily aggregate bucket store backed by a single site table (`{prefix}gds_telemetry_daily`).
 *
 * Works identically with or without external object caching (Redis/Memcached),
 * never writes to wp_options on the request path, and caps per-day query
 * cardinality so spammy `?s=` traffic cannot bloat the database.
 */
final class Store
{
    public const DB_VERSION = '1';

    public const DB_VERSION_OPTION = 'gds_telemetry_db_version';

    public const TABLE_SUFFIX = 'gds_telemetry_daily';

    public const OVERFLOW_QUERY = ':other';

    /**
     * Per-blog schema-checked cache so each request does at most one check.
     *
     * @var array<int, bool>
     */
    private array $ensuredBlogs = [];

    public function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix.self::TABLE_SUFFIX;
    }

    public function ensureTable(): void
    {
        $blogId = get_current_blog_id();
        if (($this->ensuredBlogs[$blogId] ?? false) === true) {
            return;
        }

        if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION && $this->tableExists()) {
            $this->ensuredBlogs[$blogId] = true;

            return;
        }

        global $wpdb;
        $table = $this->tableName();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            day date NOT NULL,
            metric varchar(48) NOT NULL,
            dim_hash char(32) NOT NULL,
            dims longtext NOT NULL,
            count bigint(20) unsigned NOT NULL DEFAULT 0,
            sum_value double NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            flushed_at datetime NULL DEFAULT NULL,
            PRIMARY KEY  (day,metric,dim_hash),
            KEY idx_pending (flushed_at,day)
        ) {$charset};";

        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
        $this->ensuredBlogs[$blogId] = true;
    }

    public function tableExists(): bool
    {
        global $wpdb;
        $table = $this->tableName();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));

        return $found === $table;
    }

    /**
     * Increment a daily aggregate bucket.
     *
     * @param  array<string, scalar>  $dims
     */
    public function record(
        string $metric,
        array $dims,
        int $count = 1,
        float $sumValue = 0.0,
        ?string $day = null,
        ?string $now = null,
    ): bool {
        if ($metric === '' || $count <= 0) {
            return false;
        }

        $this->ensureTable();

        global $wpdb;
        $table = $this->tableName();
        $day ??= gmdate('Y-m-d');
        $now ??= gmdate('Y-m-d H:i:s');

        $canonical = self::canonicalizeDims($dims);
        $json = self::encodeDims($canonical);
        $hash = md5($json);

        // Enforce per-day cardinality cap for query-bearing metrics so a bot
        // spraying random `?s=` or `?q=` values rolls up into `:other`.
        if (
            isset($canonical['query'])
            && is_string($canonical['query'])
            && $canonical['query'] !== ''
            && $canonical['query'] !== self::OVERFLOW_QUERY
        ) {
            $cap = Config::cardinalityCap($metric);
            if (! $this->bucketExists($day, $metric, $hash) && $this->dayMetricCount($day, $metric) >= $cap) {
                $canonical['query'] = self::OVERFLOW_QUERY;
                $json = self::encodeDims($canonical);
                $hash = md5($json);
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (day, metric, dim_hash, dims, count, sum_value, updated_at, flushed_at)
             VALUES (%s, %s, %s, %s, %d, %f, %s, NULL)
             ON DUPLICATE KEY UPDATE
                count = count + VALUES(count),
                sum_value = sum_value + VALUES(sum_value),
                updated_at = VALUES(updated_at),
                flushed_at = NULL",
            $day,
            substr($metric, 0, 48),
            $hash,
            $json,
            $count,
            $sumValue,
            $now,
        ));

        return $result !== false;
    }

    /**
     * Fetch unflushed daily aggregate buckets in deterministic order.
     *
     * @return list<array{day: string, metric: string, dim_hash: string, dims: array<string, scalar>, count: int, sum_value: float, updated_at: string}>
     */
    public function pending(int $limit = 500): array
    {
        if (! $this->tableExists()) {
            return [];
        }

        global $wpdb;
        $table = $this->tableName();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT day, metric, dim_hash, dims, count, sum_value, updated_at
             FROM {$table}
             WHERE flushed_at IS NULL
             ORDER BY day ASC, metric ASC, dim_hash ASC
             LIMIT %d",
            max(1, $limit),
        ), ARRAY_A);

        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string) ($row['dims'] ?? '{}'), true);
            $dims = [];
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    if (is_string($k) && is_scalar($v)) {
                        $dims[$k] = $v;
                    }
                }
            }

            $out[] = [
                'day' => (string) $row['day'],
                'metric' => (string) $row['metric'],
                'dim_hash' => (string) $row['dim_hash'],
                'dims' => $dims,
                'count' => (int) $row['count'],
                'sum_value' => (float) $row['sum_value'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return $out;
    }

    /**
     * Mark rows as flushed only if they were not incremented again after reading.
     *
     * @param  list<array{day: string, metric: string, dim_hash: string, updated_at: string}>  $rows
     */
    public function markFlushed(array $rows, ?string $flushedAt = null): int
    {
        if ($rows === [] || ! $this->tableExists()) {
            return 0;
        }

        global $wpdb;
        $table = $this->tableName();
        $flushedAt ??= gmdate('Y-m-d H:i:s');
        $marked = 0;

        foreach ($rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                 SET flushed_at = %s
                 WHERE day = %s AND metric = %s AND dim_hash = %s AND updated_at <= %s",
                $flushedAt,
                $row['day'],
                $row['metric'],
                $row['dim_hash'],
                $row['updated_at'],
            ));
            if (is_int($updated)) {
                $marked += $updated;
            }
        }

        return $marked;
    }

    /**
     * Delete old flushed rows and stale unflushed rows beyond the safety cap.
     */
    public function prune(int $now, ?int $flushedKeepDays = null, ?int $unflushedKeepDays = null): int
    {
        if (! $this->tableExists()) {
            return 0;
        }

        global $wpdb;
        $table = $this->tableName();
        $flushedCutoff = gmdate('Y-m-d', $now - (($flushedKeepDays ?? Config::retentionDays()) * DAY_IN_SECONDS));
        $unflushedCutoff = gmdate('Y-m-d', $now - (($unflushedKeepDays ?? Config::unflushedRetentionDays()) * DAY_IN_SECONDS));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table}
             WHERE (flushed_at IS NOT NULL AND day < %s)
                OR (flushed_at IS NULL AND day < %s)",
            $flushedCutoff,
            $unflushedCutoff,
        ));

        return is_int($deleted) ? $deleted : 0;
    }

    public function resetCache(): void
    {
        $this->ensuredBlogs = [];
    }

    private function bucketExists(string $day, string $metric, string $hash): bool
    {
        global $wpdb;
        $table = $this->tableName();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$table} WHERE day = %s AND metric = %s AND dim_hash = %s LIMIT 1",
            $day,
            $metric,
            $hash,
        ));

        return $found !== null;
    }

    private function dayMetricCount(string $day, string $metric): int
    {
        global $wpdb;
        $table = $this->tableName();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE day = %s AND metric = %s",
            $day,
            $metric,
        ));

        return (int) $count;
    }

    /**
     * @param  array<string, scalar>  $dims
     * @return array<string, scalar>
     */
    private static function canonicalizeDims(array $dims): array
    {
        ksort($dims);

        return $dims;
    }

    /**
     * @param  array<string, scalar>  $dims
     */
    private static function encodeDims(array $dims): string
    {
        $json = wp_json_encode($dims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : '{}';
    }
}
