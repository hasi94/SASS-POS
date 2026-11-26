<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\RecordConsent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Consent\ConsentRows;
use Flexipos\Notifications\Features\RecordConsent\RecordConsent;
use Flexipos\Notifications\Features\RecordConsent\RecordConsentHandler;
use Flexipos\Notifications\Features\RecordConsent\RecordConsentResult;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 13 - recording a customer's consent (AC-61, AC-103, AC-119)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<string, mixed>  $fields
 */
function recordConsent(string $customerId, array $fields, ?string $actorId): RecordConsentResult
{
    /** @var RecordConsentHandler $handler */
    $handler = app(RecordConsentHandler::class);

    return $handler->handle(new RecordConsent($customerId, $fields, $actorId));
}

/**
 * @return array<string, mixed>
 */
function marketingOptIn(): array
{
    return ['channel' => 'email', 'category' => 'marketing', 'status' => 'opted_in', 'source' => 'customer_request', 'note' => 'asked at the till'];
}

it('records a first consent: one row, recorded_by the actor, one audit row compared whole (AC-61, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $customer = NotificationsSeed::customer();

    $result = recordConsent($customer, marketingOptIn(), $actor);

    expect($result->consentId)->toMatch('/\A[0-9A-Z]{26}\z/')
        ->and(NotificationsSeed::row('notification_consents', $result->consentId))->toMatchArray([
            'id' => $result->consentId,
            'customer_id' => $customer,
            'channel' => 'email',
            'category' => 'marketing',
            'status' => 'opted_in',
            'source' => 'customer_request',
            'note' => 'asked at the till',
            'recorded_by' => $actor,
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
        ]);

    expect(NotificationsSeed::onlyAuditRow())->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_consent_recorded',
        'subject_type' => 'notification_consent',
        'subject_id' => $result->consentId,
        'before' => null,
        'after' => [
            'id' => $result->consentId,
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
            'customer_id' => $customer,
            'channel' => 'email',
            'category' => 'marketing',
            'status' => 'opted_in',
            'source' => 'customer_request',
            'note' => 'asked at the till',
            'recorded_by' => $actor,
        ],
    ]);
});

it('records the same triple twice into one row, with two audit rows, the second showing the change (AC-61)', function () {
    $actor = NotificationsSeed::admin();
    $second = NotificationsSeed::actor('second-recorder', 'notifications.consents.manage');
    $customer = NotificationsSeed::customer();

    $first = recordConsent($customer, marketingOptIn(), $actor);

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 15:00:00.000'));

    $again = recordConsent($customer, ['channel' => 'email', 'category' => 'marketing', 'status' => 'opted_out', 'source' => 'unsubscribe_request'], $second);

    expect($again->consentId)->toBe($first->consentId)
        ->and(NotificationsSeed::connection()->table('notification_consents')->count())->toBe(1)
        ->and(NotificationsSeed::row('notification_consents', $first->consentId))->toMatchArray([
            'status' => 'opted_out',
            'source' => 'unsubscribe_request',
            'note' => null,
            'recorded_by' => $second,
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 15:00:00.000',
        ]);

    $rows = NotificationsSeed::auditRows();

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'action'))->toBe(['notifications_consent_recorded', 'notifications_consent_recorded'])
        ->and($rows[1]['actor_id'])->toBe($second)
        ->and($rows[1]['before']['status'])->toBe('opted_in')
        ->and($rows[1]['after']['status'])->toBe('opted_out')
        ->and($rows[1]['subject_id'])->toBe($first->consentId);
});

it('keeps a row for each channel and each category of one customer, and for each customer (AC-61)', function () {
    $actor = NotificationsSeed::admin();
    $jane = NotificationsSeed::customer('Jane');
    $john = NotificationsSeed::customer('John');

    recordConsent($jane, marketingOptIn(), $actor);
    recordConsent($jane, array_merge(marketingOptIn(), ['channel' => 'sms']), $actor);
    recordConsent($jane, array_merge(marketingOptIn(), ['category' => 'transactional']), $actor);
    recordConsent($john, marketingOptIn(), $actor);

    expect(NotificationsSeed::connection()->table('notification_consents')->count())->toBe(4);
});

it('refuses a customer who is unknown, soft-deleted or merged away, writing nothing (AC-61)', function () {
    $actor = NotificationsSeed::admin();
    $survivor = NotificationsSeed::customer('Survivor');
    $deleted = NotificationsSeed::customer('Deleted', ['deleted_at' => NotificationsSeed::NOW]);
    $merged = NotificationsSeed::customer('Merged', ['deleted_at' => NotificationsSeed::NOW, 'merged_into_id' => $survivor]);

    foreach (['unknown' => NotificationsSeed::ulid(), 'deleted' => $deleted, 'merged' => $merged, 'malformed' => 'nope'] as $name => $customer) {
        $reason = $name === 'malformed' ? NotificationRefusal::Validation : NotificationRefusal::RecipientNotFound;

        NotificationsRefusals::expect($reason, fn () => recordConsent($customer, marketingOptIn(), $actor), $name);
    }

    expect(NotificationsSeed::connection()->table('notification_consents')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('refuses a malformed record whole, writing nothing (AC-61)', function (array $override) {
    $customer = NotificationsSeed::customer();

    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => recordConsent($customer, array_merge(marketingOptIn(), $override), NotificationsSeed::admin()));

    expect(NotificationsSeed::connection()->table('notification_consents')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
})->with([
    'in_app' => [['channel' => 'in_app']],
    'system' => [['category' => 'system']],
    'a source of 51 characters' => [['source' => str_repeat('s', 51)]],
    'a note of 256 characters' => [['note' => str_repeat('n', 256)]],
    'recorded_by supplied' => [['recorded_by' => 'someone-else']],
]);

it('catches the unique index when a pre-check misses a row, re-reads it under a lock and updates it (AC-61)', function () {
    $actor = NotificationsSeed::admin();
    $customer = NotificationsSeed::customer();
    $existing = NotificationsSeed::consent($customer, 'email', 'marketing', 'opted_out', $actor, ['source' => 'import']);

    app()->instance(ConsentRows::class, new class(app(TenantConnection::class)) extends ConsentRows
    {
        public function byTripleForUpdate(string $customerId, string $channel, string $category): ?object
        {
            static $calls = 0;

            return $calls++ === 0 ? null : parent::byTripleForUpdate($customerId, $channel, $category);
        }
    });

    $result = recordConsent($customer, marketingOptIn(), $actor);

    expect($result->consentId)->toBe($existing)
        ->and(NotificationsSeed::connection()->table('notification_consents')->count())->toBe(1)
        ->and(NotificationsSeed::row('notification_consents', $existing))->toMatchArray(['status' => 'opted_in', 'source' => 'customer_request']);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit['before']['status'])->toBe('opted_out')
        ->and($audit['after']['status'])->toBe('opted_in')
        ->and($audit['subject_id'])->toBe($existing);
});

it('does not move or create a consent when a customer is merged: the survivor has none until recorded (AC-119)', function () {
    $actor = NotificationsSeed::admin();
    $source = NotificationsSeed::customer('Source');
    $survivor = NotificationsSeed::customer('Survivor');
    $sourceConsent = NotificationsSeed::consent($source, 'email', 'marketing', 'opted_in', $actor);

    // What the customers merge does to the source row (it moves nothing of ours).
    NotificationsSeed::connection()->table('customers')->where('id', $source)->update(['deleted_at' => NotificationsSeed::NOW, 'merged_into_id' => $survivor]);

    expect(NotificationsSeed::row('notification_consents', $sourceConsent)['customer_id'])->toBe($source)
        ->and(NotificationsSeed::connection()->table('notification_consents')->where('customer_id', $survivor)->count())->toBe(0);

    NotificationsRefusals::expect(NotificationRefusal::RecipientNotFound, fn () => recordConsent($source, marketingOptIn(), $actor));
});
