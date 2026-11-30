<?php

declare(strict_types=1);

namespace Grazulex\ShareLink\Metrics;

use Grazulex\ShareLink\Contracts\MetricsSink;

/**
 * Discards every metric.
 */
class NullMetricsSink implements MetricsSink
{
    /** @param array<string,mixed> $tags */
    public function increment(string $metric, int $value = 1, array $tags = []): void {}

    /** @param array<string,mixed> $tags */
    public function gauge(string $metric, float|int $value, array $tags = []): void {}

    /** @param array<string,mixed> $tags */
    public function timing(string $metric, float|int $ms, array $tags = []): void {}
}
