<?php

namespace GeneroWP\Telemetry\Tests\Support;

use GeneroWP\Telemetry\Providers\Provider;

final class SpyProvider implements Provider
{
    public bool $configured = true;

    public bool $shouldSucceed = true;

    /**
     * @var list<array{rows: list<array<string, mixed>>, context: array<string, mixed>}>
     */
    public array $batches = [];

    public function name(): string
    {
        return 'spy';
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function send(array $rows, array $context): bool
    {
        $this->batches[] = [
            'rows' => $rows,
            'context' => $context,
        ];

        return $this->shouldSucceed;
    }
}
