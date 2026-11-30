<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Queued notification freshness
    |--------------------------------------------------------------------------
    |
    | Marketing / campaign / broadcast notifications are only useful while the
    | event they announce is current. A queued notification older than
    | `max_age_minutes` is skipped instead of being delivered late (for
    | example after a worker outage), so customers never receive a burst of
    | stale campaign emails or pushes.
    |
    | Notifications queued before this guard existed carry no timestamp.
    | `legacy_policy` decides what happens to them:
    |   - "skip": do not deliver (counted and logged) — default
    |   - "send": deliver as before
    |
    */

    'notifications' => [
        'max_age_minutes' => (int) env('QUEUED_NOTIFICATION_MAX_AGE_MINUTES', 2880),
        'legacy_policy' => env('QUEUED_NOTIFICATION_LEGACY_POLICY', 'skip'),
    ],

    /*
    | Queue names that are intentionally NOT consumed by Horizon (for example
    | queues served by a separate worker process). The orphan-queue regression
    | test ignores these.
    */
    'externally_consumed_queues' => [],
];
