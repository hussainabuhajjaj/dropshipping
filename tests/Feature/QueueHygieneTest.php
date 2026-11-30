<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendCampaignLifecycleNotification;
use App\Models\StorefrontCampaign;
use App\Notifications\Campaigns\LuckyDrawQualifiedNotification;
use App\Notifications\Marketing\BroadcastPushNotification;
use App\Notifications\Marketing\CampaignLifecycleNotification;
use App\Notifications\System\ManualNotification;
use App\Support\Queue\ExpiresWhenStale;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class QueueHygieneTest extends TestCase
{
    /**
     * Every queue name the application dispatches to must be consumed by a
     * Horizon supervisor; otherwise jobs pile up forever (as seo and
     * notifications did in production).
     */
    public function test_every_dispatched_queue_has_a_horizon_supervisor(): void
    {
        $consumed = collect(config('horizon.defaults'))
            ->flatMap(fn (array $supervisor) => (array) ($supervisor['queue'] ?? []))
            ->merge((array) config('queue_hygiene.externally_consumed_queues', []))
            ->unique()
            ->values();

        $dispatched = collect();
        $pattern = '/onQueue\(\s*[\'"]([a-z0-9_-]+)[\'"]\s*\)|public\s+(?:string\s+|\?string\s+)?\$queue\s*=\s*[\'"]([a-z0-9_-]+)[\'"]/';

        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            if (preg_match_all($pattern, $file->getContents(), $matches)) {
                $dispatched = $dispatched->merge(array_filter(array_merge($matches[1], $matches[2])));
            }
        }

        $orphans = $dispatched->unique()->diff($consumed)->values()->all();

        $this->assertNotEmpty($dispatched, 'Scanner found no queue names; the regex is broken.');
        $this->assertSame([], $orphans, 'Queues without a Horizon worker: '.implode(', ', $orphans));
    }

    public function test_seo_and_notification_supervisors_exist_with_safe_timeouts(): void
    {
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        foreach (['supervisor-notifications' => 'notifications', 'supervisor-seo' => 'seo', 'supervisor-catalog-sync' => 'media'] as $name => $queue) {
            $supervisor = config("horizon.defaults.{$name}");
            $this->assertIsArray($supervisor, "{$name} missing");
            $this->assertContains($queue, $supervisor['queue']);
            $this->assertLessThan($retryAfter, $supervisor['timeout'], "{$name} timeout must be below redis retry_after");
        }
    }

    public function test_fresh_notification_is_sent(): void
    {
        $notification = new BroadcastPushNotification('Titre', 'Message', 'promo');

        $this->assertNotNull($notification->queuedAtTimestamp);
        $this->assertTrue($notification->shouldSend(new \stdClass, 'mail'));
    }

    public function test_notification_older_than_max_age_is_skipped(): void
    {
        config(['queue_hygiene.notifications.max_age_minutes' => 60]);
        $notification = new BroadcastPushNotification('Titre', 'Message', 'promo');

        $this->travel(59)->minutes();
        $this->assertTrue($notification->shouldSend(new \stdClass, 'mail'));

        $this->travel(2)->minutes();
        $this->assertFalse($notification->shouldSend(new \stdClass, 'mail'));
    }

    public function test_legacy_backlog_notification_follows_policy(): void
    {
        $notification = new BroadcastPushNotification('Titre', 'Message', 'promo');
        $notification->queuedAtTimestamp = null; // as unserialized from a pre-guard payload

        config(['queue_hygiene.notifications.legacy_policy' => 'skip']);
        $this->assertFalse($notification->shouldSend(new \stdClass, 'mail'));

        config(['queue_hygiene.notifications.legacy_policy' => 'send']);
        $this->assertTrue($notification->shouldSend(new \stdClass, 'mail'));
    }

    public function test_legacy_serialized_payload_unserializes_as_stale(): void
    {
        // Simulate a notification serialized before the guard existed: drop the property.
        $serialized = serialize(new BroadcastPushNotification('Titre', 'Message', 'promo'));
        $legacy = preg_replace('/s:17:"queuedAtTimestamp";i:\d+;/', '', $serialized);
        $legacy = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)/', fn ($m) => $m[1].((int) $m[2] - 1), $legacy);

        $restored = unserialize($legacy);

        $this->assertNull($restored->queuedAtTimestamp);
        $this->assertTrue($restored->isStale());
    }

    public function test_every_notifications_queue_class_uses_the_guard(): void
    {
        foreach ([BroadcastPushNotification::class, CampaignLifecycleNotification::class, ManualNotification::class,
            LuckyDrawQualifiedNotification::class, SendCampaignLifecycleNotification::class] as $class) {
            $this->assertContains(ExpiresWhenStale::class, class_uses_recursive($class), $class);
        }
    }

    public function test_stale_campaign_fan_out_job_does_not_query_customers(): void
    {
        $campaign = (new ReflectionClass(StorefrontCampaign::class))->newInstanceWithoutConstructor();
        $job = new SendCampaignLifecycleNotification($campaign, 'started');
        $job->queuedAtTimestamp = now()->subDays(10)->getTimestamp();

        DB::enableQueryLog();
        $job->handle();

        $this->assertSame([], DB::getQueryLog(), 'A stale campaign job must return before touching customers.');
    }
}
