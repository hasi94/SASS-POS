<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\DispatchDueDeliveries;

use Carbon\CarbonImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveries;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveriesHandler;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 16 - notifications:dispatch-due (AC-59, AC-60, AC-116)
|--------------------------------------------------------------------------
|
| A due queued row is re-emitted only when its event was never written, when
| `dispatched_at` is earlier than `next_attempt_at`, or when `dispatched_at`
| is at least `redispatch_after_seconds` old. Every case moves a fixed clock
| by hand; the default window is 300 seconds.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    dispatchAt('2026-11-10 10:00:00.000');
});

afterEach(function () {
    if (tenancy()->current()->hasTenant()) {
        tenancy()->leave();
    }

    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function dispatchAt(string $moment): void
{
    app()->instance(RunnerClock::class, RunnerClock::fixedAt($moment));
}

function dispatchRun(): int
{
    /** @var DispatchDueDeliveriesHandler $handler */
    $handler = app(DispatchDueDeliveriesHandler::class);

    return $handler->handle(new DispatchDueDeliveries)->requeued;
}

/**
 * @return list<int> the delivery ids the outbox rows name, oldest first
 */
function dispatchedIds(): array
{
    return array_map(static fn (array $row): int => (int) $row['payload']['delivery_id'], NotificationsSeed::outbox());
}

/**
 * @param  array<string, mixed>  $overrides
 */
function dispatchSeed(array $overrides = []): int
{
    return NotificationsSeed::delivery(array_merge([
        'next_attempt_at' => '2026-11-10 10:00:00.000',
        'dispatched_at' => '2026-11-10 10:00:00.000',
    ], $overrides));
}

it('re-emits a row that was never dispatched, writes the event and sets dispatched_at (AC-59, AC-116)', function () {
    $id = dispatchSeed(['dispatched_at' => null]);

    expect(dispatchRun())->toBe(1);

    $outbox = NotificationsSeed::outbox();
    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();

    expect($outbox)->toHaveCount(1)
        ->and($outbox[0]['type'])->toBe('notification.delivery_requested')
        ->and($outbox[0]['aggregate_type'])->toBe('delivery')
        ->and($outbox[0]['aggregate_id'])->toBe($row['ref'])
        ->and($outbox[0]['payload'])->toBe(['delivery_id' => $id])
        ->and(json_decode((string) $outbox[0]['actor'], true))->toBe(['type' => 'system', 'id' => null, 'name' => null])
        ->and($row['dispatched_at'])->toBe('2026-11-10 10:00:00.000')
        ->and($row['status'])->toBe('queued')
        ->and($row['attempts'])->toBe(0);
});

it('does not re-emit a row whose event was just written, then recovers a lost one after the window (AC-59, AC-116)', function () {
    $id = dispatchSeed();

    expect(dispatchRun())->toBe(0)
        ->and(NotificationsSeed::outbox())->toBe([]);

    dispatchAt('2026-11-10 10:04:59.999');
    expect(dispatchRun())->toBe(0);

    dispatchAt('2026-11-10 10:05:00.000');
    expect(dispatchRun())->toBe(1)
        ->and(dispatchedIds())->toBe([$id])
        ->and(NotificationsSeed::connection()->table('deliveries')->where('id', $id)->value('dispatched_at'))->toBe('2026-11-10 10:05:00.000');

    // Running again before the event is consumed is harmless: the first run set dispatched_at.
    expect(dispatchRun())->toBe(0)
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(1);
});

it('wakes a transient retry once it is due, and not before (AC-59, AC-75)', function () {
    $id = dispatchSeed(['attempts' => 1, 'next_attempt_at' => '2026-11-10 10:01:00.000', 'dispatched_at' => '2026-11-10 10:00:00.000', 'error_code' => 'driver_error']);

    dispatchAt('2026-11-10 10:00:59.999');
    expect(dispatchRun())->toBe(0);

    dispatchAt('2026-11-10 10:01:00.000');
    expect(dispatchRun())->toBe(1)
        ->and(dispatchedIds())->toBe([$id]);

    expect(dispatchRun())->toBe(0);
});

it('wakes a daily-limit deferral at the next UTC midnight (AC-77, AC-59)', function () {
    $id = dispatchSeed(['next_attempt_at' => '2026-11-11 00:00:00.000', 'dispatched_at' => '2026-11-10 09:00:00.000']);

    dispatchAt('2026-11-10 23:59:59.000');
    expect(dispatchRun())->toBe(0);

    dispatchAt('2026-11-11 00:00:00.000');
    expect(dispatchRun())->toBe(1)
        ->and(dispatchedIds())->toBe([$id]);
});

it('never touches a row that is not queued, or has no due time (AC-76, AC-66)', function (string $status) {
    dispatchSeed(['status' => $status, 'next_attempt_at' => null, 'dispatched_at' => null]);
    dispatchSeed(['status' => $status, 'dispatched_at' => null]);

    expect(dispatchRun())->toBe(0)
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0);
})->with(['sent', 'delivered', 'failed', 'bounced', 'suppressed']);

it('treats a row whose dispatched_at equals its next_attempt_at as in flight (AC-116, the equal-timestamp case)', function () {
    dispatchSeed(['next_attempt_at' => '2026-11-10 09:59:59.000', 'dispatched_at' => '2026-11-10 09:59:59.000']);

    expect(dispatchRun())->toBe(0);
});

it('re-tests the due condition under the row lock and skips a row that moved in between (AC-116)', function () {
    $moved = dispatchSeed(['dispatched_at' => null]);
    $still = dispatchSeed(['dispatched_at' => null]);

    // The unlocked select names both; a worker marks the first one sent before its lock is taken.
    app()->instance(DeliveryRows::class, new class(app(TenantConnection::class), $moved) extends DeliveryRows
    {
        public function __construct(TenantConnection $tenant, private readonly int $moved)
        {
            parent::__construct($tenant);
        }

        public function dueIdsUnlocked(CarbonImmutable $now, int $redispatchAfterSeconds, int $limit): array
        {
            $ids = parent::dueIdsUnlocked($now, $redispatchAfterSeconds, $limit);

            NotificationsSeed::connection()->table('deliveries')->where('id', $this->moved)->update(['status' => 'sent']);

            return $ids;
        }
    });

    expect(dispatchRun())->toBe(1)
        ->and(dispatchedIds())->toBe([$still])
        ->and(NotificationsSeed::connection()->table('deliveries')->where('id', $moved)->value('dispatched_at'))->toBeNull();
});

it('skips a row another dispatcher dispatched between the select and the lock (AC-116)', function () {
    $taken = dispatchSeed(['dispatched_at' => null]);

    app()->instance(DeliveryRows::class, new class(app(TenantConnection::class), $taken) extends DeliveryRows
    {
        public function __construct(TenantConnection $tenant, private readonly int $taken)
        {
            parent::__construct($tenant);
        }

        public function dueIdsUnlocked(CarbonImmutable $now, int $redispatchAfterSeconds, int $limit): array
        {
            $ids = parent::dueIdsUnlocked($now, $redispatchAfterSeconds, $limit);

            // The rival's whole transaction: its event and its dispatched_at.
            NotificationsSeed::connection()->table('deliveries')->where('id', $this->taken)->update(['dispatched_at' => '2026-11-10 10:00:00.000']);

            return $ids;
        }
    });

    expect(dispatchRun())->toBe(0)
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0);
});

it('orders by next_attempt_at then id and stops at the batch size (AC-59, AC-60)', function () {
    $late = dispatchSeed(['next_attempt_at' => '2026-11-10 09:30:00.000', 'dispatched_at' => null]);
    $earlyB = dispatchSeed(['next_attempt_at' => '2026-11-10 09:00:00.000', 'dispatched_at' => null]);
    $earlyA = dispatchSeed(['next_attempt_at' => '2026-11-10 09:00:00.000', 'dispatched_at' => null]);

    config(['notifications.dispatch_batch' => 2]);

    expect(dispatchRun())->toBe(2)
        ->and(dispatchedIds())->toBe([$earlyB, $earlyA]);

    // The next run takes the one that was left.
    expect(dispatchRun())->toBe(1)
        ->and(dispatchedIds())->toBe([$earlyB, $earlyA, $late]);
});

it('rolls the event back with the dispatched_at write: one never exists without the other (AC-116)', function () {
    $id = dispatchSeed(['dispatched_at' => null]);

    app()->instance(DeliveryWriter::class, new class(app(TenantConnection::class)) extends DeliveryWriter
    {
        public function markDispatched(int $id, CarbonImmutable $now): void
        {
            throw new \RuntimeException('the dispatched_at write failed');
        }
    });

    expect(fn () => dispatchRun())->toThrow(\RuntimeException::class, 'the dispatched_at write failed')
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0)
        ->and(NotificationsSeed::connection()->table('deliveries')->where('id', $id)->value('dispatched_at'))->toBeNull();
});

it('prints the requeued count per tenant and writes no audit row (AC-59)', function () {
    dispatchSeed(['dispatched_at' => null]);
    dispatchSeed(['dispatched_at' => null]);
    tenancy()->leave();

    expect(Artisan::call('notifications:dispatch-due', ['--tenant' => ['tenant-a']]))->toBe(0);

    $output = Artisan::output();

    expect($output)->toContain('tenant-a')->toContain('2 requeued');

    notificationsEnterTenant();

    expect(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(2)
        ->and(NotificationsSeed::connection()->table('audit_logs')->count())->toBe(0);
});

it('sweeps every named tenant, and one tenant failing does not stop the rest (AC-59)', function () {
    dispatchSeed(['dispatched_at' => null]);
    tenancy()->leave();

    $exit = Artisan::call('notifications:dispatch-due', ['--tenant' => ['no-such-tenant', 'tenant-a']]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('no-such-tenant')->toContain('1 requeued');

    notificationsEnterTenant();

    expect(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(1);
});

it('fails to start, naming the key, for a batch size outside 1 to 1,000 or not a number (AC-60)', function (mixed $value) {
    config(['notifications.dispatch_batch' => $value]);
    tenancy()->leave();

    expect(Artisan::call('notifications:dispatch-due', ['--tenant' => ['tenant-a']]))->toBe(1)
        ->and(Artisan::output())->toContain('notifications.dispatch_batch');
})->with([[0], [1001], ['x']]);

it('fails to start, naming the key, for a redispatch window outside 1 to 86,400 (AC-116)', function (mixed $value) {
    config(['notifications.redispatch_after_seconds' => $value]);
    tenancy()->leave();

    expect(Artisan::call('notifications:dispatch-due', ['--tenant' => ['tenant-a']]))->toBe(1)
        ->and(Artisan::output())->toContain('notifications.redispatch_after_seconds');
})->with([[0], [86401]]);

it('schedules the command every minute, without overlapping, the lock expiring after 10 minutes (AC-59, W-4)', function () {
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        static fn ($event): bool => str_contains((string) $event->command, 'notifications:dispatch-due'),
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('* * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(10);
});
