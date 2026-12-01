<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\CountDeliveries;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveries;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveriesHandler;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 17 - delivery counts by status (AC-93, AC-104)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<array-key, mixed>  $filters
 * @return array<string, int>
 */
function countDeliveries(?string $actor, array $filters = []): array
{
    /** @var CountDeliveriesHandler $handler */
    $handler = app(CountDeliveriesHandler::class);

    return $handler->handle(new CountDeliveries($filters, $actor));
}

function countViewer(): string
{
    return NotificationsSeed::actor('viewer-'.bin2hex(random_bytes(3)), NotificationsPermissions::DELIVERIES_VIEW);
}

it('counts deliveries by status, every status present and zero when empty (AC-93)', function () {
    foreach (['queued', 'queued', 'queued', 'sent', 'sent', 'failed', 'suppressed'] as $status) {
        NotificationsSeed::delivery(['status' => $status]);
    }

    expect(countDeliveries(countViewer()))->toBe([
        'queued' => 3,
        'sent' => 2,
        'delivered' => 0,
        'failed' => 1,
        'bounced' => 0,
        'suppressed' => 1,
    ]);
});

it('counts an empty tenant as all zeros (AC-93)', function () {
    expect(countDeliveries(countViewer()))->toBe(['queued' => 0, 'sent' => 0, 'delivered' => 0, 'failed' => 0, 'bounced' => 0, 'suppressed' => 0]);
});

it('issues exactly one statement against deliveries, grouped by status (AC-93)', function () {
    NotificationsSeed::delivery();
    NotificationsSeed::delivery(['status' => 'sent']);

    $viewer = countViewer();
    $statements = [];

    NotificationsSeed::connection()->listen(static function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    countDeliveries($viewer);

    $touching = array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\bdeliveries\b/i', $sql) === 1));

    expect($touching)->toHaveCount(1)
        ->and($touching[0])->toContain('group by')->toContain('count(*)');
});

it('counts only the requested range, a date being the whole UTC day (AC-93)', function () {
    NotificationsSeed::delivery(['created_at' => '2026-11-09 23:59:59.999', 'status' => 'failed']);
    NotificationsSeed::delivery(['created_at' => '2026-11-10 00:00:00.000', 'status' => 'sent']);
    NotificationsSeed::delivery(['created_at' => '2026-11-10 23:59:59.999', 'status' => 'sent']);
    NotificationsSeed::delivery(['created_at' => '2026-11-11 00:00:00.000', 'status' => 'queued']);

    $viewer = countViewer();

    expect(countDeliveries($viewer, ['created_from' => '2026-11-10', 'created_to' => '2026-11-10']))->toMatchArray(['sent' => 2, 'failed' => 0, 'queued' => 0])
        ->and(countDeliveries($viewer, ['created_from' => '2026-11-10T00:00:00Z', 'created_to' => '2026-11-10T00:00:00Z']))->toMatchArray(['sent' => 1])
        ->and(countDeliveries($viewer, ['created_to' => '2026-11-09']))->toMatchArray(['failed' => 1, 'sent' => 0]);
});

it('refuses an invalid range or any other filter, naming it (AC-93)', function (array $filters, string $field) {
    $refused = NotificationsRefusals::capture(fn () => countDeliveries(countViewer(), $filters));

    expect($refused->reason)->toBe(NotificationRefusal::Validation);

    if ($field !== '') {
        expect($refused->field)->toBe($field);
    }
})->with([
    'a loose date' => [['created_from' => '2026-1-5'], 'created_from'],
    'an end before the start' => [['created_from' => '2026-11-10', 'created_to' => '2026-11-01'], 'created_to'],
    'a status filter' => [['status' => 'sent'], ''],
]);

it('counts only the entered tenant (tenant scoping)', function () {
    NotificationsSeed::delivery();

    AccessTenantFixture::switchTo('tenant-b');

    expect(countDeliveries(NotificationsSeed::actor('viewer-b', NotificationsPermissions::DELIVERIES_VIEW))['queued'])->toBe(0);
});

it('refuses a caller without deliveries.view before any statement runs (AC-104)', function () {
    NotificationsSeed::delivery();

    foreach ([null, NotificationsSeed::nobody(), NotificationsSeed::actor('retrier', NotificationsPermissions::DELIVERIES_RETRY)] as $actor) {
        NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => countDeliveries($actor));
    }
});
