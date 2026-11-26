<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\ListConsents;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Features\ListConsents\ListConsents;
use Flexipos\Notifications\Features\ListConsents\ListConsentsHandler;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 13 - listing a customer's consents (AC-69)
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

function listConsents(string $customerId, ?string $actorId, mixed $limit = null, mixed $cursor = null): Page
{
    /** @var ListConsentsHandler $handler */
    $handler = app(ListConsentsHandler::class);

    return $handler->handle(new ListConsents($customerId, $limit, $cursor, $actorId));
}

function consentsViewer(): string
{
    return NotificationsSeed::actor('viewer', 'notifications.consents.view');
}

it('lists every consent of the customer, ordered by channel then category, and nobody else\'s (AC-69)', function () {
    $recorder = NotificationsSeed::admin();
    $jane = NotificationsSeed::customer('Jane');
    $john = NotificationsSeed::customer('John');

    $smsMarketing = NotificationsSeed::consent($jane, 'sms', 'marketing', 'opted_out', $recorder, ['note' => 'STOP by phone', 'updated_at' => '2026-11-09 08:00:00.000']);
    $emailTransactional = NotificationsSeed::consent($jane, 'email', 'transactional', 'opted_in', $recorder);
    $emailMarketing = NotificationsSeed::consent($jane, 'email', 'marketing', 'opted_in', $recorder);
    NotificationsSeed::consent($john, 'email', 'marketing', 'opted_in', $recorder);

    $page = listConsents($jane, consentsViewer());

    expect(array_column($page->rows, 'id'))->toBe([$emailMarketing, $emailTransactional, $smsMarketing])
        ->and($page->nextCursor)->toBeNull()
        ->and($page->rows[2])->toBe([
            'id' => $smsMarketing,
            'created_at' => NotificationsSeed::NOW,
            'updated_at' => '2026-11-09 08:00:00.000',
            'customer_id' => $jane,
            'channel' => 'sms',
            'category' => 'marketing',
            'status' => 'opted_out',
            'source' => 'staff',
            'note' => 'STOP by phone',
            'recorded_by' => $recorder,
        ]);
});

it('returns an empty page for a customer with no consent, not a refusal', function () {
    $page = listConsents(NotificationsSeed::customer(), consentsViewer());

    expect($page->rows)->toBe([])
        ->and($page->nextCursor)->toBeNull();
});

it('refuses an unknown customer as recipient_not_found and a malformed id as validation (AC-69)', function () {
    $viewer = consentsViewer();

    NotificationsRefusals::expect(NotificationRefusal::RecipientNotFound, fn () => listConsents(NotificationsSeed::ulid(), $viewer));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => listConsents('nope', $viewer));
});

it('still lists the history of a customer who has since been merged away or deleted', function () {
    $recorder = NotificationsSeed::admin();
    $survivor = NotificationsSeed::customer('Survivor');
    $merged = NotificationsSeed::customer('Merged', ['deleted_at' => NotificationsSeed::NOW, 'merged_into_id' => $survivor]);
    $consent = NotificationsSeed::consent($merged, 'email', 'marketing', 'opted_in', $recorder);

    $viewer = consentsViewer();

    expect(array_column(listConsents($merged, $viewer)->rows, 'id'))->toBe([$consent])
        ->and(listConsents($survivor, $viewer)->rows)->toBe([]);
});

it('pages as the template list does: an opaque cursor, a refused page size (AC-69, AC-37)', function () {
    $recorder = NotificationsSeed::admin();
    $customer = NotificationsSeed::customer();
    $viewer = consentsViewer();

    $ids = [
        NotificationsSeed::consent($customer, 'email', 'marketing', 'opted_in', $recorder),
        NotificationsSeed::consent($customer, 'email', 'transactional', 'opted_in', $recorder),
        NotificationsSeed::consent($customer, 'push', 'marketing', 'opted_in', $recorder),
    ];

    $first = listConsents($customer, $viewer, 2);
    $second = listConsents($customer, $viewer, 2, $first->nextCursor);

    expect(array_column($first->rows, 'id'))->toBe([$ids[0], $ids[1]])
        ->and($first->nextCursor)->not->toBeNull()
        ->and(array_column($second->rows, 'id'))->toBe([$ids[2]])
        ->and($second->nextCursor)->toBeNull();

    foreach ([0, 101, '5'] as $bad) {
        NotificationsRefusals::expect(NotificationRefusal::PageSizeInvalid, fn () => listConsents($customer, $viewer, $bad));
    }

    NotificationsRefusals::expect(NotificationRefusal::CursorInvalid, fn () => listConsents($customer, $viewer, 2, 'garbage!'));
});
