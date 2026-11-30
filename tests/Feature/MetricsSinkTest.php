<?php

declare(strict_types=1);

use Grazulex\ShareLink\Contracts\MetricsSink;
use Grazulex\ShareLink\Events\ShareLinkAccessed;
use Grazulex\ShareLink\Events\ShareLinkCreated;
use Grazulex\ShareLink\Events\ShareLinkRevoked;
use Grazulex\ShareLink\Metrics\CacheMetricsSink;
use Grazulex\ShareLink\Metrics\LogMetricsSink;
use Grazulex\ShareLink\Metrics\NullMetricsSink;
use Grazulex\ShareLink\Models\ShareLink;
use Illuminate\Support\Facades\Cache;
use Psr\Log\LoggerInterface;

final class RecordingMetricsSinkForTest implements MetricsSink
{
    /** @var list<array{string,int|float,array<string,mixed>}> */
    public array $records = [];

    public function increment(string $metric, int $value = 1, array $tags = []): void
    {
        $this->records[] = [$metric, $value, $tags];
    }

    public function gauge(string $metric, float|int $value, array $tags = []): void
    {
        $this->records[] = [$metric, $value, $tags];
    }

    public function timing(string $metric, float|int $ms, array $tags = []): void
    {
        $this->records[] = [$metric, $ms, $tags];
    }
}

function metricsTestLink(): ShareLink
{
    return ShareLink::create(['resource' => '/tmp/metrics.txt', 'token' => 'met-'.bin2hex(random_bytes(4))]);
}

it('binds the cache sink by default', function (): void {
    expect(app()->bound(MetricsSink::class))->toBeTrue()
        ->and(app(MetricsSink::class))->toBeInstanceOf(CacheMetricsSink::class);
});

it('counts events in the cache when metrics are enabled', function (): void {
    config()->set('sharelink.observability.enabled', true);
    config()->set('sharelink.observability.metrics', true);

    $link = metricsTestLink();
    event(new ShareLinkCreated($link));
    event(new ShareLinkAccessed($link));
    event(new ShareLinkAccessed($link));
    event(new ShareLinkRevoked($link));

    /** @var CacheMetricsSink $sink */
    $sink = app(MetricsSink::class);

    expect($sink->get('sharelink.created'))->toBe(1)
        ->and($sink->get('sharelink.created', ['has_password' => 0]))->toBe(1)
        ->and($sink->get('sharelink.accessed'))->toBe(2)
        ->and($sink->get('sharelink.revoked'))->toBe(1)
        ->and($sink->get('sharelink.expired'))->toBeNull()
        ->and(Cache::get('sharelink:metrics:sharelink.accessed'))->toBe(2);
});

it('records nothing when metrics are disabled', function (): void {
    config()->set('sharelink.observability.enabled', true);
    config()->set('sharelink.observability.metrics', false);

    event(new ShareLinkCreated(metricsTestLink()));

    /** @var CacheMetricsSink $sink */
    $sink = app(MetricsSink::class);

    expect($sink->get('sharelink.created'))->toBeNull();
});

it('uses the configured cache store and prefix', function (): void {
    config()->set('cache.stores.metrics', ['driver' => 'array']);
    config()->set('sharelink.observability.sink.cache_store', 'metrics');
    config()->set('sharelink.observability.sink.prefix', 'custom:');

    app(MetricsSink::class)->increment('hits', 3);

    expect(Cache::store('metrics')->get('custom:hits'))->toBe(3)
        ->and(Cache::get('custom:hits'))->toBeNull();
});

it('stores gauges and aggregates timings in the cache sink', function (): void {
    $sink = new CacheMetricsSink(Cache::store(), 'm:');

    $sink->gauge('active', 5);
    $sink->gauge('active', 7);
    $sink->gauge('active', 2, ['disk' => 'local']);
    $sink->timing('download', 100);
    $sink->timing('download', 50.5);

    expect($sink->get('active'))->toBe(7)
        ->and($sink->get('active', ['disk' => 'local']))->toBe(2)
        ->and($sink->timings('download'))->toBe([
            'count' => 2,
            'total_ms' => 150.5,
            'avg_ms' => 75.25,
            'last_ms' => 50.5,
        ])
        ->and($sink->timings('missing'))->toBe([
            'count' => 0,
            'total_ms' => 0.0,
            'avg_ms' => null,
            'last_ms' => null,
        ]);
});

it('builds tag keys independently of tag order', function (): void {
    $sink = new CacheMetricsSink(Cache::store(), 'm:');

    expect($sink->key('x', ['b' => true, 'a' => 1]))->toBe('m:x{a=1,b=1}')
        ->and($sink->key('x', ['a' => 1, 'b' => true]))->toBe('m:x{a=1,b=1}')
        ->and($sink->key('x'))->toBe('m:x');
});

it('writes metrics as log entries with the log sink', function (): void {
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('log')->once()->with('debug', 'ShareLink metric', [
        'metric' => 'sharelink.created',
        'type' => 'counter',
        'value' => 1,
        'tags' => ['has_password' => 1],
    ]);
    $logger->shouldReceive('log')->once()->with('debug', 'ShareLink metric', [
        'metric' => 'sharelink.download',
        'type' => 'timing',
        'value' => 12.5,
        'tags' => [],
    ]);

    $sink = new LogMetricsSink($logger, 'debug');
    $sink->increment('sharelink.created', 1, ['has_password' => 1]);
    $sink->timing('sharelink.download', 12.5);
});

it('resolves the log and null drivers from config', function (): void {
    config()->set('sharelink.observability.sink.driver', 'log');
    expect(app(MetricsSink::class))->toBeInstanceOf(LogMetricsSink::class);

    config()->set('sharelink.observability.sink.driver', 'null');
    expect(app(MetricsSink::class))->toBeInstanceOf(NullMetricsSink::class);
});

it('resolves a custom sink class from config', function (): void {
    config()->set('sharelink.observability.sink.driver', RecordingMetricsSinkForTest::class);

    expect(app(MetricsSink::class))->toBeInstanceOf(RecordingMetricsSinkForTest::class);
});

it('rejects an unknown driver', function (): void {
    config()->set('sharelink.observability.sink.driver', 'nope');

    app(MetricsSink::class);
})->throws(InvalidArgumentException::class);

it('lets an application binding take precedence over the default sink', function (): void {
    config()->set('sharelink.observability.enabled', true);
    config()->set('sharelink.observability.metrics', true);

    $recorder = new RecordingMetricsSinkForTest();
    app()->instance(MetricsSink::class, $recorder);

    event(new ShareLinkCreated(metricsTestLink()));

    expect($recorder->records)->toBe([['sharelink.created', 1, ['has_password' => 0]]]);
});
