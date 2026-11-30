<?php

declare(strict_types=1);

namespace Grazulex\ShareLink;

use Grazulex\ShareLink\Console\CreateShareLink;
use Grazulex\ShareLink\Console\ListShareLinks;
use Grazulex\ShareLink\Console\NotifyMissedShareLinks;
use Grazulex\ShareLink\Console\PruneShareLinks;
use Grazulex\ShareLink\Console\RevokeShareLink;
use Grazulex\ShareLink\Contracts\MetricsSink;
use Grazulex\ShareLink\Metrics\MetricsSinkFactory;
use Grazulex\ShareLink\Services\ShareLinkManager;
use Grazulex\ShareLink\Support\ShareLinkObserver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;

class ShareLinkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sharelink.php', 'sharelink');
        $this->app->singleton(ShareLinkManager::class, fn (): ShareLinkManager => new ShareLinkManager());

        // Default metrics sink, chosen by sharelink.observability.sink.driver.
        // An application binding of MetricsSink always takes precedence.
        $this->app->bindIf(MetricsSink::class, fn (): MetricsSink => new MetricsSinkFactory($this->app)->make());
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/sharelink.php' => config_path('sharelink.php'),
        ], 'sharelink-config');

        if (! class_exists('CreateShareLinksTable')) {
            $this->publishes([
                __DIR__.'/../database/migrations/create_share_links_table.php' => database_path('migrations/'.date('Y_m_d_His').'_create_share_links_table.php'),
            ], 'sharelink-migrations');
        }

        // Upgrade path for existing installations: adds the download_count column
        $this->publishes([
            __DIR__.'/../database/migrations/add_download_count_to_share_links_table.php' => database_path('migrations/'.date('Y_m_d_His').'_add_download_count_to_share_links_table.php'),
        ], 'sharelink-migrations-download-count');

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneShareLinks::class,
                NotifyMissedShareLinks::class,
                CreateShareLink::class,
                RevokeShareLink::class,
                ListShareLinks::class,
            ]);
            // Register scheduler callback
            $this->app->afterResolving(Schedule::class, function (Schedule $schedule): void {
                if ((bool) config('sharelink.schedule.prune.enabled', true)) {
                    $expr = (string) config('sharelink.schedule.prune.expression', '0 3 * * *');
                    $schedule->command('sharelink:prune')->cron($expr)->name('sharelink:prune');
                }
                if ((bool) config('sharelink.notifications.enabled', false) && (bool) config('sharelink.schedule.notify_missed.enabled', true)) {
                    $expr = (string) config('sharelink.schedule.notify_missed.expression', '0 * * * *');
                    $schedule->command('sharelink:notify-missed')->cron($expr)->name('sharelink:notify-missed');
                }
            });
        }

        // Subscribe to events for observability (logs/metrics) and owner notifications
        /** @var Dispatcher $events */
        $events = $this->app['events'];
        if ((bool) config('sharelink.observability.enabled', true) || (bool) config('sharelink.notifications.enabled', false)) {
            $events->subscribe(ShareLinkObserver::class);
        }
    }
}
