<?php

declare(strict_types=1);

namespace Grazulex\ShareLink\Metrics;

use Grazulex\ShareLink\Contracts\MetricsSink;
use Psr\Log\LoggerInterface;

/**
 * Writes every metric as a structured log entry.
 */
class LogMetricsSink implements MetricsSink
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $level = 'info',
    ) {}

    /** @param array<string,mixed> $tags */
    public function increment(string $metric, int $value = 1, array $tags = []): void
    {
        $this->write('counter', $metric, $value, $tags);
    }

    /** @param array<string,mixed> $tags */
    public function gauge(string $metric, float|int $value, array $tags = []): void
    {
        $this->write('gauge', $metric, $value, $tags);
    }

    /** @param array<string,mixed> $tags */
    public function timing(string $metric, float|int $ms, array $tags = []): void
    {
        $this->write('timing', $metric, $ms, $tags);
    }

    /** @param array<string,mixed> $tags */
    private function write(string $type, string $metric, float|int $value, array $tags): void
    {
        $this->logger->log($this->level, 'ShareLink metric', [
            'metric' => $metric,
            'type' => $type,
            'value' => $value,
            'tags' => $tags,
        ]);
    }
}
