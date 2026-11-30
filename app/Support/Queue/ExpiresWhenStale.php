<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Lets a queued notification (or job) refuse to run once it is too old.
 *
 * Call stampQueuedAt() in the constructor. Laravel calls shouldSend() for
 * every notifiable/channel before delivering a queued notification; jobs call
 * isStale() at the top of handle().
 *
 * Objects serialized before this trait existed unserialize with a null
 * timestamp and are handled by config('queue_hygiene.notifications.legacy_policy').
 */
trait ExpiresWhenStale
{
    public ?int $queuedAtTimestamp = null;

    protected function stampQueuedAt(): void
    {
        $this->queuedAtTimestamp = now()->getTimestamp();
    }

    public function isStale(): bool
    {
        if ($this->queuedAtTimestamp === null) {
            return config('queue_hygiene.notifications.legacy_policy', 'skip') !== 'send';
        }

        $maxAgeSeconds = max(1, (int) config('queue_hygiene.notifications.max_age_minutes', 2880)) * 60;

        return (now()->getTimestamp() - $this->queuedAtTimestamp) > $maxAgeSeconds;
    }

    /**
     * Laravel's queued-notification hook; returning false drops this delivery.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $this->isStale()) {
            return true;
        }

        $this->recordStaleSkip($channel);

        return false;
    }

    protected function recordStaleSkip(string $channel = 'job'): void
    {
        $key = 'queue_hygiene:stale_skipped:'.static::class;

        try {
            $count = (int) Cache::increment($key);
        } catch (\Throwable) {
            $count = 1;
        }

        // One log line per 500 skips per class keeps a 10k+ backlog drain readable.
        if ($count % 500 === 1) {
            Log::info('Skipped stale queued notification', [
                'class' => static::class,
                'channel' => $channel,
                'queued_at' => $this->queuedAtTimestamp,
                'legacy' => $this->queuedAtTimestamp === null,
                'skipped_so_far' => $count,
            ]);
        }
    }
}
