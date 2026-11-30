<?php

declare(strict_types=1);

namespace Grazulex\ShareLink\Metrics;

use Grazulex\ShareLink\Contracts\MetricsSink;
use Illuminate\Contracts\Cache\Repository;

/**
 * Stores metrics in the cache.
 *
 * - counters are incremented (one total key, plus one key per tag set when tags are given);
 * - gauges keep the last value;
 * - timings keep a count, a total and the last duration (in milliseconds).
 */
class CacheMetricsSink implements MetricsSink
{
    public function __construct(
        private readonly Repository $cache,
        private readonly string $prefix = 'sharelink:metrics:',
        private readonly ?int $ttl = null,
    ) {}

    /** @param array<string,mixed> $tags */
    public function increment(string $metric, int $value = 1, array $tags = []): void
    {
        $this->incrementKey($this->key($metric), $value);

        if ($tags !== []) {
            $this->incrementKey($this->key($metric, $tags), $value);
        }
    }

    /** @param array<string,mixed> $tags */
    public function gauge(string $metric, float|int $value, array $tags = []): void
    {
        $this->cache->put($this->key($metric, $tags), $value, $this->ttl);
    }

    /** @param array<string,mixed> $tags */
    public function timing(string $metric, float|int $ms, array $tags = []): void
    {
        $base = $this->key($metric, $tags).':timing';

        $this->incrementKey($base.':count', 1);

        $total = $this->cache->get($base.':total_ms', 0);
        $total = is_numeric($total) ? $total + 0 : 0;
        $this->cache->put($base.':total_ms', $total + $ms, $this->ttl);
        $this->cache->put($base.':last_ms', $ms, $this->ttl);
    }

    /**
     * Read a counter or gauge value (null when nothing was recorded).
     *
     * @param  array<string,mixed>  $tags
     */
    public function get(string $metric, array $tags = []): int|float|null
    {
        $value = $this->cache->get($this->key($metric, $tags));

        return is_numeric($value) ? $value + 0 : null;
    }

    /**
     * Read the aggregated timings of a metric.
     *
     * @param  array<string,mixed>  $tags
     * @return array{count:int,total_ms:float,avg_ms:float|null,last_ms:float|null}
     */
    public function timings(string $metric, array $tags = []): array
    {
        $base = $this->key($metric, $tags).':timing';

        $count = $this->cache->get($base.':count', 0);
        $count = is_numeric($count) ? (int) $count : 0;
        $total = $this->cache->get($base.':total_ms', 0);
        $total = is_numeric($total) ? (float) $total : 0.0;
        $last = $this->cache->get($base.':last_ms');

        return [
            'count' => $count,
            'total_ms' => $total,
            'avg_ms' => $count > 0 ? $total / $count : null,
            'last_ms' => is_numeric($last) ? (float) $last : null,
        ];
    }

    /**
     * Build the cache key of a metric. Tags are sorted so their order does not matter.
     *
     * @param  array<string,mixed>  $tags
     */
    public function key(string $metric, array $tags = []): string
    {
        $key = $this->prefix.$metric;

        if ($tags === []) {
            return $key;
        }

        ksort($tags);
        $parts = [];
        foreach ($tags as $name => $value) {
            $parts[] = $name.'='.$this->stringify($value);
        }

        return $key.'{'.implode(',', $parts).'}';
    }

    private function incrementKey(string $key, int $value): void
    {
        // Some stores (database, memcached) do not create missing keys on increment
        $this->cache->add($key, 0, $this->ttl);
        $this->cache->increment($key, $value);
    }

    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value);
    }
}
