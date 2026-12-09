<?php

namespace GeneroWP\Telemetry\Providers;

final class NullProvider implements Provider
{
    public function name(): string
    {
        return 'null';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function send(array $rows, array $context): bool
    {
        return true;
    }
}
