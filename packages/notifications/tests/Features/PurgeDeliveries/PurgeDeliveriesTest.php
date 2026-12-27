<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\PurgeDeliveries;

use Carbon\CarbonImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveries;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveriesHandler;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveriesResult;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040b plan step 23 - the retention purge and its command (B3, B4, B5
| notifications half on the stand-in, B16; C-1 to C-8)
|--------------------------------------------------------------------------
|
| The clock is fixed at 2026-11-10 10:00:00 and the retention is the default
| 90 days, so the cutoff is 2026-08-12 10:00:00.000. A row "n days old" was
| created n days before the clock.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const PURGE_NOW = '2026-11-10 10:00:00.000';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    purgeClockAt(PURGE_NOW);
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

function purgeClockAt(string $moment): void
{
    app()->instance(RunnerClock::class, RunnerClock::fixedAt($moment));
}

function purgeRun(): PurgeDeliveriesResult
{
    /** @var PurgeDeliveriesHandler $handler */
    $handler = app(PurgeDeliveriesHandler::class);

    return $handler->handle(new PurgeDeliveries);
}

function purgeCutoff(): string
{
    return CarbonImmutable::parse(PURGE_NOW)->subDays(90)->format('Y-m-d H:i:s.v');
}

function purgeAgo(int $days): string
{
    return CarbonImmutable::parse(PURGE_NOW)->subDays($days)->format('Y-m-d H:i:s.v');
}

/**
 * A delivery created `$days` days before the clock, in the given status.
 *
 * @param  array<string, mixed>  $overrides
 */
function purgeSeed(string $status, int $days, array $overrides = []): int
{
    return NotificationsSeed::delivery(array_merge([
        'status' => $status,
        'created_at' => purgeAgo($days),
        'updated_at' => purgeAgo($days),
    ], $overrides));
}

/**
 * @return list<int> every delivery id still stored
 */
function purgeSurvivors(): array
{
    return array_map(
        static fn (mixed $id): int => (int) $id,
        NotificationsSeed::connection()->table('deliveries')->orderBy('id')->pluck('id')->all(),
    );
}

/**
 * @return array<string, mixed>
 */
function purgeRow(int $id): array
{
    return (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();
}

it('deletes every terminal delivery older than the period and keeps the fresh ones (B4)', function (string $status) {
    $old = purgeSeed($status, 91);
    $fresh = purgeSeed($status, 10);

    $result = purgeRun();

    expect(purgeSurvivors())->toBe([$fresh])
        ->and($result->deleted)->toBe(1)
        ->and($result->expired)->toBe(0)
        ->and($result->cutoff)->toBe(purgeCutoff())
        ->and($old)->not->toBe($fresh);
})->with(['delivered', 'failed', 'bounced', 'suppressed', 'sent']);

it('treats a created_at equal to the cutoff as inside the period and one millisecond earlier as outside (B4)', function () {
    $exact = purgeSeed('delivered', 0, ['created_at' => purgeCutoff()]);
    $earlier = purgeSeed('delivered', 0, ['created_at' => CarbonImmutable::parse(purgeCutoff())->subMilliseconds(1)->format('Y-m-d H:i:s.v')]);

    purgeRun();

    expect(purgeSurvivors())->toBe([$exact])
        ->and($earlier)->not->toBe($exact);
});

it('expires a queued delivery older than the period, deletes nothing the same run, and counts no attempt (B4, C-2, C-3)', function () {
    $stale = purgeSeed('queued', 120, ['attempts' => 2, 'error_code' => 'driver_error', 'error' => 'timeout']);
    $fresh = purgeSeed('queued', 5);

    $result = purgeRun();
    $row = purgeRow($stale);

    expect($result->expired)->toBe(1)
        ->and($result->deleted)->toBe(0)
        ->and(purgeSurvivors())->toBe([$stale, $fresh])
        ->and($row['status'])->toBe('failed')
        ->and($row['error_code'])->toBe('expired')
        ->and($row['error'])->toBeNull()
        ->and($row['attempts'])->toBe(2)
        ->and($row['updated_at'])->toBe(PURGE_NOW)
        ->and(purgeRow($fresh)['status'])->toBe('queued');
});

it('deletes an expired row on a later run, however soon, and never in the run that expired it (Q-1, C-3)', function () {
    $stale = purgeSeed('queued', 120);

    expect(purgeRun()->deleted)->toBe(0);

    // The same instant again: still not deleted, it was expired at this very clock value.
    expect(purgeRun()->deleted)->toBe(0)
        ->and(purgeSurvivors())->toBe([$stale]);

    purgeClockAt('2026-11-10 10:01:00.000');

    $next = purgeRun();

    expect($next->deleted)->toBe(1)
        ->and($next->expired)->toBe(0)
        ->and(purgeSurvivors())->toBe([]);
});

it('deletes a row that an earlier run expired, in the same run that finds nothing left to expire (C-3)', function () {
    $earlier = purgeSeed('failed', 200, ['error_code' => 'expired', 'updated_at' => purgeAgo(100)]);
    $plain = purgeSeed('failed', 200, ['error_code' => 'driver_error']);

    $result = purgeRun();

    expect($result->deleted)->toBe(2)
        ->and($result->expired)->toBe(0)
        ->and(purgeSurvivors())->toBe([])
        ->and($earlier)->not->toBe($plain);
});

it('expires a queued row whose stored channel is unreadable, without throwing (C-2)', function () {
    $odd = purgeSeed('queued', 120, ['channel' => 'carrier_pigeon']);
    $normal = purgeSeed('queued', 120);

    $result = purgeRun();

    expect($result->expired)->toBe(2)
        ->and(purgeRow($odd)['status'])->toBe('failed')
        ->and(purgeRow($odd)['error_code'])->toBe('expired')
        ->and(purgeRow($normal)['error_code'])->toBe('expired');
});

it('deletes failed rows the fix round introduced, whatever their recipient, on age alone (C-4)', function (array $overrides) {
    purgeSeed('failed', 100, $overrides);
    $fresh = purgeSeed('failed', 1, $overrides);

    $result = purgeRun();

    expect($result->deleted)->toBe(1)
        ->and(purgeSurvivors())->toBe([$fresh]);
})->with([
    'delivery_corrupt' => [['error_code' => 'delivery_corrupt', 'error' => 'The stored channel cannot be read.', 'channel' => 'carrier_pigeon', 'category' => 'unheard_of']],
    'recipient_address_invalid' => [['error_code' => 'recipient_address_invalid', 'recipient' => null]],
    'recipient_address_missing' => [['error_code' => 'recipient_address_missing', 'recipient' => null]],
    'an empty recipient' => [['recipient' => '']],
]);

it('neither expires nor deletes a row whose status it does not know (C-4)', function () {
    $unknown = purgeSeed('archived', 400);
    $known = purgeSeed('delivered', 400);

    $result = purgeRun();

    expect($result->deleted)->toBe(1)
        ->and($result->expired)->toBe(0)
        ->and(purgeSurvivors())->toBe([$unknown]);
});

it('works in bounded batches of purge_batch, each its own statement (B4, C-5)', function () {
    config(['notifications.purge_batch' => 2]);

    for ($i = 0; $i < 5; $i++) {
        purgeSeed('delivered', 100);
    }

    $kept = purgeSeed('delivered', 1);

    $deletes = 0;
    NotificationsSeed::connection()->listen(static function ($query) use (&$deletes): void {
        if (preg_match('/\Adelete from "deliveries"/i', ltrim($query->sql)) === 1) {
            $deletes++;
        }
    });

    $result = purgeRun();

    expect($result->deleted)->toBe(5)
        ->and($deletes)->toBe(3)
        ->and(purgeSurvivors())->toBe([$kept]);
});

it('expires in batches too, every stale queued row in the end (B4)', function () {
    config(['notifications.purge_batch' => 2]);

    for ($i = 0; $i < 5; $i++) {
        purgeSeed('queued', 100);
    }

    expect(purgeRun()->expired)->toBe(5)
        ->and(NotificationsSeed::connection()->table('deliveries')->where('error_code', 'expired')->count())->toBe(5);
});

it('writes one audit row with the counts, a null actor and no delivery content (B4, B16, C-8)', function () {
    purgeSeed('queued', 120, ['subject' => 'SECRET-SUBJECT', 'body' => 'SECRET-BODY', 'recipient' => 'secret@example.test']);
    purgeSeed('delivered', 120, ['subject' => 'SECRET-SUBJECT', 'body' => 'SECRET-BODY', 'recipient' => 'secret@example.test']);

    purgeRun();

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit['module'])->toBe('notifications')
        ->and($audit['action'])->toBe('notifications_deliveries_purged')
        ->and($audit['actor_id'])->toBeNull()
        ->and($audit['subject_type'])->toBe('deliveries_purge')
        ->and($audit['subject_id'])->toMatch('/\A[0-9A-HJKMNP-TV-Z]{26}\z/')
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toBe(['cutoff' => purgeCutoff(), 'expired' => 1, 'deleted' => 1])
        ->and(json_encode($audit))->not->toContain('SECRET');
});

it('uses a fresh subject id for each run that changes something (C-8)', function () {
    purgeSeed('delivered', 120);
    purgeRun();

    purgeSeed('delivered', 120);
    purgeClockAt('2026-11-10 10:01:00.000');
    purgeRun();

    $ids = array_map(static fn (array $row): string => (string) $row['subject_id'], NotificationsSeed::auditRows());

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->not->toBe($ids[1]);
});

it('changes nothing, writes no audit row and does not error when there is nothing to purge (B4)', function () {
    purgeSeed('delivered', 5);
    purgeSeed('queued', 5);
    $before = NotificationsSeed::snapshot('deliveries');

    $result = purgeRun();

    expect($result->expired)->toBe(0)
        ->and($result->deleted)->toBe(0)
        ->and(NotificationsSeed::snapshot('deliveries'))->toBe($before)
        ->and(NotificationsSeed::audit())->toBe([]);

    $empty = purgeRun();

    expect($empty->deleted)->toBe(0);
});

it('leaves the in-app row, with its delivery link set to null, when the delivery is purged (B3, B5)', function () {
    $employee = NotificationsSeed::employee('inbox-owner');
    $delivery = purgeSeed('delivered', 100, ['channel' => 'in_app', 'recipient_type' => 'employee', 'recipient_id' => $employee, 'recipient' => null]);
    $notification = NotificationsSeed::notification($employee, ['delivery_id' => $delivery]);

    purgeRun();

    $row = NotificationsSeed::row('notifications', $notification);

    expect(purgeSurvivors())->toBe([])
        ->and($row)->not->toBeNull()
        ->and($row['delivery_id'])->toBeNull()
        ->and($row['title'])->toBe('Hello');
});

it('fails to start, naming the key, for a retention outside 7 to 3,650 or not a number, and writes nothing (B4)', function (mixed $value) {
    config(['notifications.retention_days' => $value]);
    $id = purgeSeed('delivered', 4000);

    expect(fn () => purgeRun())->toThrow(LogicException::class, 'notifications.retention_days')
        ->and(purgeSurvivors())->toBe([$id]);
})->with([[6], [3651], ['x']]);

it('takes a retention of exactly 7 and exactly 3,650 (B4)', function (int $days) {
    config(['notifications.retention_days' => $days]);
    $old = purgeSeed('delivered', $days + 1);
    $inside = purgeSeed('delivered', $days);

    purgeRun();

    expect(purgeSurvivors())->toBe([$inside])
        ->and($old)->not->toBe($inside);
})->with([[7], [3650]]);

it('is not stopped by an unrelated invalid setting: it reads only retention_days and purge_batch (C-5)', function () {
    config(['notifications.page_size' => 0, 'notifications.max_attempts' => 'x', 'notifications.dispatch_batch' => 0]);
    purgeSeed('delivered', 100);

    expect(purgeRun()->deleted)->toBe(1);
});

it('refuses a purge_batch outside 1 to 5,000 by name (C-5)', function (mixed $value) {
    config(['notifications.purge_batch' => $value]);

    expect(fn () => purgeRun())->toThrow(LogicException::class, 'notifications.purge_batch');
})->with([[0], [5001]]);

it('audits the committed counts and then rethrows when a later batch fails (C-8)', function () {
    config(['notifications.purge_batch' => 2]);

    for ($i = 0; $i < 5; $i++) {
        purgeSeed('delivered', 100);
    }

    app()->instance(DeliveryWriter::class, new class(app(TenantConnection::class)) extends DeliveryWriter
    {
        private int $calls = 0;

        public function deletePurgeable(array $ids): int
        {
            if (++$this->calls === 2) {
                throw new RuntimeException('the second batch failed');
            }

            return parent::deletePurgeable($ids);
        }
    });

    expect(fn () => purgeRun())->toThrow(RuntimeException::class, 'the second batch failed')
        ->and(purgeSurvivors())->toHaveCount(3);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit['action'])->toBe('notifications_deliveries_purged')
        ->and($audit['after'])->toBe(['cutoff' => purgeCutoff(), 'expired' => 0, 'deleted' => 2]);
});

it('writes no audit row when the very first batch fails (C-8)', function () {
    purgeSeed('delivered', 100);

    app()->instance(DeliveryWriter::class, new class(app(TenantConnection::class)) extends DeliveryWriter
    {
        public function deletePurgeable(array $ids): int
        {
            throw new RuntimeException('the first batch failed');
        }
    });

    expect(fn () => purgeRun())->toThrow(RuntimeException::class, 'the first batch failed')
        ->and(NotificationsSeed::audit())->toBe([])
        ->and(purgeSurvivors())->toHaveCount(1);
});

it('prints the counts per tenant from the command (B4)', function () {
    purgeSeed('queued', 120);
    purgeSeed('delivered', 120);
    tenancy()->leave();

    expect(Artisan::call('notifications:purge-deliveries', ['--tenant' => ['tenant-a']]))->toBe(0);

    expect(Artisan::output())->toContain('tenant-a')->toContain('1 expired')->toContain('1 deleted');

    notificationsEnterTenant();

    expect(purgeSurvivors())->toHaveCount(1);
});

it('sweeps every named tenant, and one tenant failing does not stop the rest (B4)', function () {
    purgeSeed('delivered', 120);
    tenancy()->leave();

    $exit = Artisan::call('notifications:purge-deliveries', ['--tenant' => ['no-such-tenant', 'tenant-a']]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('no-such-tenant')->toContain('1 deleted');

    notificationsEnterTenant();

    expect(purgeSurvivors())->toBe([]);
});

it('fails to start, naming the key, for a retention of 6 or 3,651 and touches no tenant (B4)', function (mixed $value) {
    config(['notifications.retention_days' => $value]);
    $id = purgeSeed('delivered', 4000);
    tenancy()->leave();

    expect(Artisan::call('notifications:purge-deliveries', ['--tenant' => ['tenant-a']]))->toBe(1)
        ->and(Artisan::output())->toContain('notifications.retention_days');

    notificationsEnterTenant();

    expect(purgeSurvivors())->toBe([$id]);
})->with([[6], [3651]]);

it('fails to start, naming the key, for a bad purge_batch (C-5)', function () {
    config(['notifications.purge_batch' => 0]);
    tenancy()->leave();

    expect(Artisan::call('notifications:purge-deliveries', ['--tenant' => ['tenant-a']]))->toBe(1)
        ->and(Artisan::output())->toContain('notifications.purge_batch');
});

it('schedules the command daily, without overlapping, with an explicit 60 minute lock expiry (C-7)', function () {
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        static fn ($event): bool => str_contains((string) $event->command, 'notifications:purge-deliveries'),
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 0 * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(60);
});

/**
 * The purge's two locking selects, as the SQL they ran (review W-1).
 *
 * @return list<string>
 */
function purgeSelectsDuring(callable $run): array
{
    $selects = [];
    NotificationsSeed::connection()->listen(static function ($query) use (&$selects): void {
        if (preg_match('/\Aselect /i', ltrim($query->sql)) === 1 && str_contains($query->sql, 'created_at" <')) {
            $selects[] = $query->sql;
        }
    });

    $run();

    return $selects;
}

it('selects what it purges in (created_at, id) order, the order of the (status, created_at) index (W-1)', function () {
    config(['notifications.purge_batch' => 10]);

    purgeSeed('delivered', 100);
    purgeSeed('queued', 100);

    $selects = purgeSelectsDuring(static fn () => purgeRun());

    expect($selects)->not->toBe([]);

    foreach ($selects as $sql) {
        expect($sql)->toContain('order by "created_at" asc, "id" asc')
            ->and($sql)->not->toContain('order by "id"');
    }
});

it('returns the expirable rows oldest created_at first, id breaking ties, however the ids run (W-1)', function () {
    $newest = purgeSeed('queued', 100);
    $oldest = purgeSeed('queued', 120);
    $tieA = purgeSeed('queued', 110);
    $tieB = purgeSeed('queued', 110);
    purgeSeed('queued', 5);
    purgeSeed('delivered', 200);

    /** @var DeliveryRows $rows */
    $rows = app(DeliveryRows::class);
    $found = $rows->expirableForUpdate(purgeCutoff(), 10);

    expect(array_map(static fn (object $row): int => (int) $row->id, $found))->toBe([$oldest, $tieA, $tieB, $newest])
        ->and(array_map(static fn (object $row): string => (string) $row->status, $found))->toBe(['queued', 'queued', 'queued', 'queued'])
        ->and(array_map(static fn (object $row): int => (int) $row->id, $rows->expirableForUpdate(purgeCutoff(), 2)))->toBe([$oldest, $tieA]);
});

it('returns the purgeable ids oldest first within a status, one status after another, up to the limit (W-1)', function () {
    $deliveredNew = purgeSeed('delivered', 100);
    $deliveredOld = purgeSeed('delivered', 130);
    $sentOnly = purgeSeed('sent', 95);
    $failedOld = purgeSeed('failed', 140);
    $failedNew = purgeSeed('failed', 92);
    purgeSeed('delivered', 10);
    purgeSeed('queued', 200);

    /** @var DeliveryRows $rows */
    $rows = app(DeliveryRows::class);
    $all = $rows->purgeableIdsForUpdate(purgeCutoff(), PURGE_NOW, 100);

    expect($all)->toHaveCount(5)
        ->and(array_slice($all, 0, 2))->toBe([$sentOnly, $deliveredOld])
        ->and(array_slice($all, 2, 1))->toBe([$deliveredNew])
        ->and(array_slice($all, 3))->toBe([$failedOld, $failedNew])
        ->and($rows->purgeableIdsForUpdate(purgeCutoff(), PURGE_NOW, 3))->toBe([$sentOnly, $deliveredOld, $deliveredNew])
        ->and($rows->purgeableIdsForUpdate(purgeCutoff(), PURGE_NOW, 4))->toBe([$sentOnly, $deliveredOld, $deliveredNew, $failedOld]);
});

it('keeps the boundary, the same-run exclusion and the batch count when the delete spans several statuses (W-1)', function () {
    config(['notifications.purge_batch' => 2]);

    $expiredNow = purgeSeed('failed', 100, ['error_code' => 'expired', 'updated_at' => PURGE_NOW]);
    $expiredBefore = purgeSeed('failed', 100, ['error_code' => 'expired', 'updated_at' => purgeAgo(1)]);
    $exact = purgeSeed('sent', 0, ['created_at' => purgeCutoff()]);

    foreach (['delivered', 'bounced', 'suppressed', 'sent'] as $status) {
        purgeSeed($status, 100);
    }

    /** @var DeliveryRows $rows */
    $rows = app(DeliveryRows::class);
    $ids = $rows->purgeableIdsForUpdate(purgeCutoff(), PURGE_NOW, 100);

    expect($ids)->toHaveCount(5)
        ->and($ids)->not->toContain($expiredNow)
        ->and($ids)->not->toContain($exact)
        ->and($ids)->toContain($expiredBefore);

    $deletes = 0;
    NotificationsSeed::connection()->listen(static function ($query) use (&$deletes): void {
        if (preg_match('/\Adelete from "deliveries"/i', ltrim($query->sql)) === 1) {
            $deletes++;
        }
    });

    expect(purgeRun()->deleted)->toBe(5)
        ->and($deletes)->toBe(3)
        ->and(purgeSurvivors())->toBe([$expiredNow, $exact]);
});

it('B5, stand-in half: purging a delivery clears the communication\'s reference and keeps the communication (T-040b step 26)', function () {
    $customer = NotificationsSeed::customer();
    $old = purgeSeed('sent', 91, ['recipient_id' => $customer]);
    $fresh = purgeSeed('sent', 10, ['recipient_id' => $customer]);

    $connection = NotificationsSeed::connection();
    $linkedToOld = NotificationsSeed::ulid();
    $linkedToFresh = NotificationsSeed::ulid();

    foreach ([[$linkedToOld, $old], [$linkedToFresh, $fresh]] as [$id, $deliveryId]) {
        $connection->table('customer_communications')->insert([
            'id' => $id, 'created_at' => NotificationsSeed::NOW, 'updated_at' => NotificationsSeed::NOW,
            'customer_id' => $customer, 'channel' => 'email', 'direction' => 'out', 'occurred_at' => NotificationsSeed::NOW,
            'delivery_id' => $deliveryId,
        ]);
    }

    purgeRun();

    expect(purgeSurvivors())->toBe([$fresh])
        ->and($connection->table('customer_communications')->count())->toBe(2)
        ->and($connection->table('customer_communications')->where('id', $linkedToOld)->value('delivery_id'))->toBeNull()
        ->and((int) $connection->table('customer_communications')->where('id', $linkedToFresh)->value('delivery_id'))->toBe($fresh);
});
