<?php

namespace GeneroWP\Telemetry\Providers;

/**
 * A telemetry sink that receives batched daily aggregate rows during cron flush.
 */
interface Provider
{
    public function name(): string;

    public function isConfigured(): bool;

    /**
     * Deliver one batch of aggregate rows. Return true when accepted so the
     * store marks the batch as flushed; return false to retry on the next run.
     *
     * @param  list<array{day: string, metric: string, dim_hash: string, dims: array<string, scalar>, count: int, sum_value: float, updated_at: string}>  $rows
     * @param  array{site_url: string, host: string, blog_id: int, sent_at: string}  $context
     */
    public function send(array $rows, array $context): bool;
}
