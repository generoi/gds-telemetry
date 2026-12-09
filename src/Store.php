<?php

namespace GeneroWP\Telemetry;

/**
 * Daily aggregate bucket store backed by a single site table (`{prefix}gds_telemetry_daily`).
 *
 * Days are stored in UTC (`gmdate('Y-m-d')`) to align with Aktio/CDN daily
 * partitions. Works identically with or without external object caching, never
 * writes to wp_options on the request path, and enforces a per-day row cap on
 * every metric so spam traffic cannot bloat the database.
 */
final class Store
{
    public const DB_VERSION = '2';

    public const DB_VERSION_OPTION = 'gds_telemetry_db_version';

    public const TABLE_SUFFIX = 'gds_telemetry_daily';

    public const OVERFLOW_VALUE = ':other';

    /** @deprecated Use OVERFLOW_VALUE. */
    public const OVERFLOW_QUERY = self::OVERFLOW_VALUE;

    /** Dimensions rolled into `:other` once a metric hits its daily row cap. */
    private const UNBOUNDED_DIMS = ['query', 'path'];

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

        if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION) {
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
            dims varchar(1024) NOT NULL,
            count bigint(20) unsigned NOT NULL DEFAULT 0,
            sum_value double NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            flushed_at datetime NULL DEFAULT NULL,
            PRIMARY KEY  (day,metric,dim_hash),
            KEY idx_pending (flushed_at,day)
        ) {$charset};";

        dbDelta($sql);

        // Autoloaded (tiny option) so hot-path ensureTable() costs zero queries.
        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, true);
        $this->ensuredBlogs[$blogId] = true;
    }

    public function tableExists(): bool
    {
        global $wpdb;
        $table = $this->tableName();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        return $found === $table;
    }

    /**
     * Increment a daily aggregate bucket (UTC day).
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
        $metric = substr(trim($metric), 0, 48);
        if ($metric === '' || $count <= 0) {
            return false;
        }

        if ($day !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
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

        // Fast path: if this exact bucket already exists, increment in 1 query.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET count = count + %d,
                 sum_value = sum_value + %f,
                 updated_at = %s,
                 flushed_at = NULL
             WHERE day = %s AND metric = %s AND dim_hash = %s",
            $count,
            $sumValue,
            $now,
            $day,
            $metric,
            $hash,
        ));

        if ($updated === 1) {
            return true;
        }

        // New bucket: enforce the per-day row cap for every metric so spam on
        // query strings, form paths, or custom dimensions cannot bloat the DB.
        $cap = Config::cardinalityCap($metric);
        if ($this->dayMetricCount($day, $metric) >= $cap) {
            $rolled = self::rollIntoOverflow($canonical);
            if ($rolled === null) {
                return false;
            }
            $canonical = self::canonicalizeDims($rolled);
            $json = self::encodeDims($canonical);
            $hash = md5($json);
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
            $metric,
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
     * Mark rows as flushed only if their exact `count` snapshot has not changed
     * since `pending()` read them (safe even for same-second increments).
     *
     * @param  list<array{day: string, metric: string, dim_hash: string, count: int, updated_at?: string}>  $rows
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
                 WHERE day = %s AND metric = %s AND dim_hash = %s AND count = %d",
                $flushedAt,
                $row['day'],
                $row['metric'],
                $row['dim_hash'],
                $row['count'],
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
     * Roll unbounded dimensions (`query`, `path`) into `:other`. Returns null
     * when no unbounded dimension exists and the metric is already at cap.
     *
     * @param  array<string, scalar>  $dims
     * @return array<string, scalar>|null
     */
    private static function rollIntoOverflow(array $dims): ?array
    {
        $changed = false;
        foreach (self::UNBOUNDED_DIMS as $key) {
            if (isset($dims[$key]) && is_string($dims[$key]) && $dims[$key] !== '' && $dims[$key] !== self::OVERFLOW_VALUE) {
                $dims[$key] = self::OVERFLOW_VALUE;
                $changed = true;
            }
        }

        return $changed ? $dims : null;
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
