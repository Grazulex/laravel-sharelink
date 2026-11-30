<?php

declare(strict_types=1);

namespace Grazulex\ShareLink\Metrics;

use Grazulex\ShareLink\Contracts\MetricsSink;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Builds the default MetricsSink from the `sharelink.observability.sink` configuration.
 */
class MetricsSinkFactory
{
    public function __construct(private readonly Container $app) {}

    public function make(): MetricsSink
    {
        $driver = config('sharelink.observability.sink.driver', 'cache');
        $driver = is_string($driver) ? mb_trim($driver) : '';

        return match (mb_strtolower($driver)) {
            'cache' => $this->cache(),
            'log' => $this->log(),
            '', 'null', 'none' => new NullMetricsSink(),
            default => $this->custom($driver),
        };
    }

    private function cache(): CacheMetricsSink
    {
        $store = config('sharelink.observability.sink.cache_store');
        $prefix = config('sharelink.observability.sink.prefix', 'sharelink:metrics:');
        $ttl = config('sharelink.observability.sink.ttl');

        /** @var CacheFactory $cache */
        $cache = $this->app->make('cache');

        return new CacheMetricsSink(
            $cache->store(is_string($store) && $store !== '' ? $store : null),
            is_string($prefix) ? $prefix : 'sharelink:metrics:',
            is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : null,
        );
    }

    private function log(): LogMetricsSink
    {
        $channel = config('sharelink.observability.sink.log_channel');
        $level = config('sharelink.observability.sink.log_level', 'info');

        return new LogMetricsSink(
            Log::channel(is_string($channel) && $channel !== '' ? $channel : null),
            is_string($level) && $level !== '' ? $level : 'info',
        );
    }

    private function custom(string $class): MetricsSink
    {
        if (! class_exists($class) || ! is_subclass_of($class, MetricsSink::class)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid ShareLink metrics driver [%s]: use "cache", "log", "null" or a class implementing %s.',
                $class,
                MetricsSink::class,
            ));
        }

        /** @var MetricsSink */
        return $this->app->make($class);
    }
}
