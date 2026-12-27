<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Qa;

use Carbon\CarbonImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveries;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveriesHandler;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040b QA - the retention purge, adversarially (B3, B4, B5, B16)
|--------------------------------------------------------------------------
|
| The developer file proves each rule once. These cases attack the seams: the
| boundary on the QUEUED side (the developer pinned it for terminal rows
| only), a backlog bigger than one batch in both phases, the three-run
| lifecycle of a stale queued row, and tenant isolation of the purge (the
| second fixture tenant must keep every old row and every audit row).
|
| The clock is fixed at 2026-11-10 10:00:00.000; the default retention of 90
| days puts the cutoff at 2026-08-12 10:00:00.000.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

const QPG_NOW = '2026-11-10 10:00:00.000';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt(QPG_NOW));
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

function qpgAgo(int $days, int $extraMilliseconds = 0): string
{
    return CarbonImmutable::parse(QPG_NOW)->subDays($days)->subMilliseconds($extraMilliseconds)->format('Y-m-d H:i:s.v');
}

/**
 * @param  array<string, mixed>  $overrides
 */
function qpgSeed(string $status, string $createdAt, array $overrides = []): int
{
    return NotificationsSeed::delivery(array_merge(['status' => $status, 'created_at' => $createdAt, 'updated_at' => $createdAt], $overrides));
}

/**
 * @return array{expired: int, deleted: int}
 */
function qpgRun(): array
{
    $result = app(PurgeDeliveriesHandler::class)->handle(new PurgeDeliveries);

    return ['expired' => $result->expired, 'deleted' => $result->deleted];
}

/**
 * @return array<int, array{status: string, error_code: ?string}>
 */
function qpgState(): array
{
    $state = [];

    foreach (NotificationsSeed::connection()->table('deliveries')->orderBy('id')->get() as $row) {
        $state[(int) $row->id] = ['status' => (string) $row->status, 'error_code' => $row->error_code === null ? null : (string) $row->error_code];
    }

    return $state;
}

it('B4: a queued delivery created exactly at the cutoff, and a fresh one, are left queued; one millisecond older is expired, and none of them is deleted', function () {
    $fresh = qpgSeed('queued', qpgAgo(1));
    $exact = qpgSeed('queued', qpgAgo(90));
    $older = qpgSeed('queued', qpgAgo(90, 1));

    expect(qpgRun())->toBe(['expired' => 1, 'deleted' => 0])
        ->and(qpgState())->toBe([
            $fresh => ['status' => 'queued', 'error_code' => null],
            $exact => ['status' => 'queued', 'error_code' => null],
            $older => ['status' => 'failed', 'error_code' => 'expired'],
        ]);
});

it('B4: a stale queued row is never deleted by the run that expired it, whatever the batch size, and every one of many is expired', function (int $batch) {
    config(['notifications.purge_batch' => $batch]);

    $ids = [];

    foreach (range(1, 7) as $n) {
        $ids[] = qpgSeed('queued', qpgAgo(120 + $n));
    }

    $old = qpgSeed('delivered', qpgAgo(200));

    expect(qpgRun())->toBe(['expired' => 7, 'deleted' => 1]);

    $state = qpgState();

    expect(array_keys($state))->toBe($ids)
        ->and(array_unique(array_column($state, 'error_code')))->toBe(['expired'])
        ->and(isset($state[$old]))->toBeFalse();
})->with(['one' => [1], 'two' => [2], 'three' => [3], 'seven' => [7], 'default' => [500]]);

it('B4: the lifecycle of a stale queued row over three runs is queued, then failed/expired and kept, then deleted, then nothing, with one audit row per run that changed something', function () {
    $stale = qpgSeed('queued', qpgAgo(100));
    $terminal = qpgSeed('failed', qpgAgo(100), ['error_code' => 'provider_error']);

    expect(qpgRun())->toBe(['expired' => 1, 'deleted' => 1])
        ->and(array_keys(qpgState()))->toBe([$stale]);

    expect(qpgRun())->toBe(['expired' => 0, 'deleted' => 0]);

    // The second run, a moment later in the same instant, still did not touch it: only a LATER clock may.
    expect(array_keys(qpgState()))->toBe([$stale]);

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.001'));

    expect(qpgRun())->toBe(['expired' => 0, 'deleted' => 1])
        ->and(qpgState())->toBe([])
        ->and(qpgRun())->toBe(['expired' => 0, 'deleted' => 0])
        ->and($terminal)->not->toBe($stale);

    $audit = NotificationsSeed::auditRows();

    expect($audit)->toHaveCount(2);

    foreach ($audit as $row) {
        expect($row['action'])->toBe('notifications_deliveries_purged')
            ->and($row['module'])->toBe('notifications');
    }
});

it('B4, B16: the audit row of a run holds the counts and the cutoff only, never a delivery\'s subject, body or recipient', function () {
    qpgSeed('delivered', qpgAgo(100), ['subject' => 'QA-SUBJECT-PRIVATE', 'body' => 'QA-BODY-PRIVATE', 'recipient' => 'qa-private@example.test']);
    qpgSeed('queued', qpgAgo(100), ['subject' => 'QA-SUBJECT-PRIVATE-2', 'body' => 'QA-BODY-PRIVATE-2', 'recipient' => 'qa-private-2@example.test']);

    qpgRun();

    $dump = json_encode(NotificationsSeed::connection()->table('audit_logs')->get()->all(), JSON_PARTIAL_OUTPUT_ON_ERROR);

    expect($dump)->toContain('notifications_deliveries_purged');

    foreach (['QA-SUBJECT-PRIVATE', 'QA-BODY-PRIVATE', 'qa-private'] as $private) {
        expect(str_contains((string) $dump, $private) ? $private : null)->toBeNull();
    }
});

it('B4: the purge in one tenant leaves the other tenant\'s old rows, its in-app rows and its audit untouched', function () {
    $actor = NotificationsSeed::employee('qa-purge-a');
    qpgSeed('delivered', qpgAgo(200));
    NotificationsSeed::notification($actor, ['created_at' => qpgAgo(400), 'updated_at' => qpgAgo(400)]);

    tenancy()->leave();
    notificationsEnterTenant('tenant-b');

    $bOld = qpgSeed('delivered', qpgAgo(200));
    $bQueued = qpgSeed('queued', qpgAgo(200));
    $bActor = NotificationsSeed::employee('qa-purge-b');
    $bNotification = NotificationsSeed::notification($bActor, ['created_at' => qpgAgo(400), 'updated_at' => qpgAgo(400)]);
    $before = [NotificationsSeed::snapshot('deliveries'), NotificationsSeed::connection()->table('audit_logs')->count()];

    tenancy()->leave();

    expect(Artisan::call('notifications:purge-deliveries', ['--tenant' => ['tenant-a']]))->toBe(0);

    notificationsEnterTenant('tenant-b');

    expect(NotificationsSeed::snapshot('deliveries'))->toBe($before[0])
        ->and(array_keys($before[0]))->toBe([$bOld, $bQueued])
        ->and(NotificationsSeed::connection()->table('audit_logs')->count())->toBe($before[1])
        ->and(NotificationsSeed::row('notifications', $bNotification))->not->toBeNull();

    tenancy()->leave();
    notificationsEnterTenant();

    expect(NotificationsSeed::connection()->table('deliveries')->count())->toBe(0)
        ->and(NotificationsSeed::connection()->table('notifications')->count())->toBe(1);
});

it('B4: the command with no --tenant sweeps both fixture tenants, and a literal asterisk is an unknown tenant id (exit 1), not a wildcard', function () {
    qpgSeed('delivered', qpgAgo(200));
    tenancy()->leave();
    notificationsEnterTenant('tenant-b');
    qpgSeed('delivered', qpgAgo(200));
    tenancy()->leave();

    expect(Artisan::call('notifications:purge-deliveries', ['--tenant' => ['*']]))->toBe(1)
        ->and(Artisan::output())->toContain('*');

    notificationsEnterTenant('tenant-b');
    expect(NotificationsSeed::connection()->table('deliveries')->count())->toBe(1);
    tenancy()->leave();

    $exit = Artisan::call('notifications:purge-deliveries');

    // Whatever else the fleet holds, the two fixture tenants are both swept clean.
    expect(Artisan::output())->toContain('tenant-a')->toContain('tenant-b');

    notificationsEnterTenant('tenant-b');
    expect(NotificationsSeed::connection()->table('deliveries')->count())->toBe(0)
        ->and($exit)->toBeIn([0, 1]);
});
