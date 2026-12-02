<?php

declare(strict_types=1);

return [
    'route' => [
        'prefix' => 'share',
        'middleware' => [
            Grazulex\ShareLink\Http\Middleware\EnsureShareLinkIsValid::class,
        ],
    ],
    'management' => [
        'enabled' => env('SHARELINK_MANAGEMENT_ENABLED', true),
        'middleware' => [
            // e.g., 'web', 'auth' (needed for the authenticated user to be resolved)
        ],
        // Authorization of management actions (revoke/extend). The link token alone never allows them.
        // When a Gate ability is set, it decides: set to 'manage-sharelinks' and define
        // Gate::define('manage-sharelinks', fn ($user, $link) => ...).
        // Without a gate, only the authenticated creator of the link (created_by, see user_tracking) is allowed.
        'gate' => env('SHARELINK_MANAGEMENT_GATE', null),
    ],
    'signed' => [
        // If enabled, helper methods will generate signed URLs; when required, access must be signed
        'enabled' => env('SHARELINK_SIGNED_ENABLED', true),
        'required' => env('SHARELINK_SIGNED_REQUIRED', false),
        // Default TTL in minutes for temporary signed URLs
        'ttl' => env('SHARELINK_SIGNED_TTL', 15),
    ],

    'burn' => [
        // If enabled, links marked as burn-after-reading will be revoked immediately after first successful access
        'enabled' => env('SHARELINK_BURN_ENABLED', true),
        // If true, auto-treat max_clicks = 1 as burn-after-reading even without metadata flag
        'auto_max_clicks' => env('SHARELINK_BURN_AUTO', false),
        // Strategy can be 'revoke' (default) or 'delete' (hard delete). We keep 'revoke' for audit + prune.
        'strategy' => env('SHARELINK_BURN_STRATEGY', 'revoke'),
        // Metadata key used to mark a link as burn-after-reading
        'flag_key' => 'burn_after_reading',
    ],

    'limits' => [
        // Default maximum number of actual file downloads per link (null or 0 = unlimited).
        // Counted separately from clicks (download_count); per-link metadata.max_downloads overrides it.
        'max_downloads' => env('SHARELINK_MAX_DOWNLOADS', null),
        'ip' => [
            // Arrays of IPs or CIDR blocks. If 'allow' is non-empty, only those IPs are allowed.
            // 'deny' is always enforced; per-link metadata can override/augment (metadata.ip_allow/ip_deny)
            'allow' => [],
            'deny' => [],
        ],
        'rate' => [
            'enabled' => env('SHARELINK_RATE_ENABLED', false),
            // Max attempts allowed within decay seconds per token
            'max' => env('SHARELINK_RATE_MAX', 60),
            'decay' => env('SHARELINK_RATE_DECAY', 60), // seconds
        ],
        'password' => [
            'enabled' => env('SHARELINK_PASSWORD_LIMIT_ENABLED', true),
            'max' => env('SHARELINK_PASSWORD_LIMIT_MAX', 5),
            'decay' => env('SHARELINK_PASSWORD_LIMIT_DECAY', 600), // seconds
        ],
    ],
    'delivery' => [
        // If true and serving local files, set X-Sendfile header instead of streaming
        'x_sendfile' => env('SHARELINK_X_SENDFILE', false),

        // If set, use X-Accel-Redirect with this internal location prefix (e.g., '/protected')
        'x_accel_redirect' => env('SHARELINK_X_ACCEL_REDIRECT', null),
    ],

    'schedule' => [
        'prune' => [
            'enabled' => env('SHARELINK_SCHEDULE_PRUNE', true),
            // Cron expression or aliases like '@daily'; defaults to 3:00 AM daily
            'expression' => env('SHARELINK_SCHEDULE_PRUNE_EXPRESSION', '0 3 * * *'),
            'description' => 'sharelink:prune',
        ],
        'notify_missed' => [
            // Only registered when notifications are enabled
            'enabled' => env('SHARELINK_SCHEDULE_NOTIFY_MISSED', true),
            'expression' => env('SHARELINK_SCHEDULE_NOTIFY_MISSED_EXPRESSION', '0 * * * *'),
        ],
    ],

    'notifications' => [
        // Opt-in: notify the link owner about first access, reached limits and missed deadlines
        'enabled' => env('SHARELINK_NOTIFICATIONS_ENABLED', false),
        'channels' => ['mail'],
        // Fallback recipient (email) when a link has no metadata.notify and no resolvable owner
        'to' => env('SHARELINK_NOTIFICATIONS_TO', null),
        // User model used to resolve the owner from created_by (defaults to auth.providers.users.model)
        'owner_model' => null,
        'events' => [
            'first_access' => true,
            'limit_reached' => true,
            'deadline_missed' => true,
        ],
    ],

    'observability' => [
        'enabled' => env('SHARELINK_OBSERVABILITY_ENABLED', true),
        'log' => env('SHARELINK_OBSERVABILITY_LOG', true),
        'metrics' => env('SHARELINK_OBSERVABILITY_METRICS', false),
        // no tokens/IPs in logs; only non-PII fields are included

        // Default metrics sink, used when 'metrics' is enabled and the application
        // does not bind its own Grazulex\ShareLink\Contracts\MetricsSink implementation.
        'sink' => [
            // 'cache' (counters in the cache), 'log' (structured log entries), 'null' (discard),
            // or the class name of a MetricsSink implementation
            'driver' => env('SHARELINK_METRICS_DRIVER', 'cache'),
            // Cache driver options (null store = default cache store, null ttl = keep forever)
            'cache_store' => env('SHARELINK_METRICS_CACHE_STORE', null),
            'prefix' => env('SHARELINK_METRICS_PREFIX', 'sharelink:metrics:'),
            'ttl' => env('SHARELINK_METRICS_TTL', null), // seconds
            // Log driver options (null channel = default log channel)
            'log_channel' => env('SHARELINK_METRICS_LOG_CHANNEL', null),
            'log_level' => env('SHARELINK_METRICS_LOG_LEVEL', 'info'),
        ],
    ],

    'user_tracking' => [
        // Enable user tracking (created_by column)
        'enabled' => env('SHARELINK_USER_TRACKING_ENABLED', false),
        // Type of user ID: 'bigint', 'uuid', 'ulid'
        'user_id_type' => env('SHARELINK_USER_ID_TYPE', 'bigint'),
        // User table name
        'user_table' => env('SHARELINK_USER_TABLE', 'users'),
        // Add foreign key constraint (set to false if you want to handle it manually)
        'add_foreign_key' => env('SHARELINK_ADD_FOREIGN_KEY', true),
    ],
];
