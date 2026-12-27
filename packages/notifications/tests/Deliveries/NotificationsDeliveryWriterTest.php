<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Deliveries;

use Carbon\CarbonImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use InvalidArgumentException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 15 - the one writer of deliveries.status (AC-70, AC-71,
| AC-74 to AC-77, AC-79, AC-81, AC-82, AC-116)
|--------------------------------------------------------------------------
|
| Rows are seeded directly and handed to the writer the way a handler hands
| it the row it locked. An illegal move throws `invalid_transition` and leaves
| the row byte for byte as it was.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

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

function writerNow(string $at = '2026-11-10 12:00:00.000'): CarbonImmutable
{
    return CarbonImmutable::parse($at);
}

function writerRow(int $id): object
{
    $row = NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();

    if ($row === null) {
        throw new InvalidArgumentException('No such delivery.');
    }

    return $row;
}

function writerSubject(): DeliveryWriter
{
    /** @var DeliveryWriter $writer */
    $writer = app(DeliveryWriter::class);

    return $writer;
}

/**
 * @return array<string, mixed>
 */
function writerFields(int $id): array
{
    return (array) writerRow($id);
}

it('moves queued to sent with every listed field in one write (AC-74)', function () {
    $id = NotificationsSeed::delivery(['attempts' => 1, 'error_code' => 'driver_error', 'error' => 'earlier']);

    writerSubject()->markSent(writerRow($id), 'log', 'log:'.$id, writerNow());

    expect(array_diff_key(writerFields($id), ['ref' => 1, 'idempotency_key' => 1, 'idempotency_key_hash' => 1, 'payload_hash' => 1, 'recipient_id' => 1]))->toBe([
        'id' => $id,
        'channel' => 'email',
        'template_key' => 'order.receipt',
        'locale' => 'en',
        'category' => 'transactional',
        'recipient_type' => 'customer',
        'recipient' => 'jane@example.test',
        'subject' => 'Hello Jane',
        'body' => 'Dear Jane, thank you.',
        'in_app' => null,
        'provider' => 'log',
        'status' => 'sent',
        'provider_ref' => 'log:'.$id,
        'error_code' => null,
        'error' => null,
        'attempts' => 2,
        'source_event_id' => null,
        'next_attempt_at' => NotificationsSeed::NOW,
        'last_attempt_at' => '2026-11-10 12:00:00.000',
        'dispatched_at' => NotificationsSeed::NOW,
        'sent_at' => '2026-11-10 12:00:00.000',
        'delivered_at' => null,
        'created_at' => NotificationsSeed::NOW,
        'updated_at' => '2026-11-10 12:00:00.000',
    ]);
});

it('moves an in-app delivery queued to delivered with both timestamps, and refuses it for any other channel (AC-83, AC-70)', function () {
    $inApp = NotificationsSeed::delivery(['channel' => 'in_app', 'recipient_type' => 'employee', 'category' => 'system', 'recipient' => null]);
    $email = NotificationsSeed::delivery();

    writerSubject()->markDelivered(writerRow($inApp), writerNow());

    expect(writerFields($inApp))->toMatchArray([
        'status' => 'delivered',
        'attempts' => 1,
        'sent_at' => '2026-11-10 12:00:00.000',
        'delivered_at' => '2026-11-10 12:00:00.000',
        'last_attempt_at' => '2026-11-10 12:00:00.000',
        'provider' => null,
    ]);

    $before = writerFields($email);

    NotificationsRefusals::expect(NotificationRefusal::InvalidTransition, fn () => writerSubject()->markDelivered(writerRow($email), writerNow()));

    expect(writerFields($email))->toBe($before);
});

it('moves queued to failed, counting the attempt only when a driver was called (AC-73, AC-76)', function () {
    $called = NotificationsSeed::delivery(['attempts' => 4]);
    $notCalled = NotificationsSeed::delivery(['attempts' => 1]);

    writerSubject()->markFailed(writerRow($called), 'max_attempts_exceeded', 'driver_error', true, 'log', writerNow());
    writerSubject()->markFailed(writerRow($notCalled), 'channel_not_configured', null, false, null, writerNow());

    expect(writerFields($called))->toMatchArray(['status' => 'failed', 'error_code' => 'max_attempts_exceeded', 'error' => 'driver_error', 'attempts' => 5, 'provider' => 'log', 'last_attempt_at' => '2026-11-10 12:00:00.000'])
        ->and(writerFields($notCalled))->toMatchArray(['status' => 'failed', 'error_code' => 'channel_not_configured', 'error' => null, 'attempts' => 1, 'last_attempt_at' => null, 'provider' => null]);
});

it('truncates a stored error to 500 characters and an error code to 50 (AC-81)', function () {
    $id = NotificationsSeed::delivery();

    writerSubject()->markFailed(writerRow($id), str_repeat('c', 80), str_repeat('é', 900), true, 'log', writerNow());

    expect(mb_strlen((string) writerFields($id)['error']))->toBe(500)
        ->and(mb_strlen((string) writerFields($id)['error_code']))->toBe(50);
});

it('moves queued to suppressed, attempts unchanged and no sent timestamp (AC-66)', function () {
    $id = NotificationsSeed::delivery(['attempts' => 2]);

    writerSubject()->markSuppressed(writerRow($id), NotificationRefusal::ConsentOptedOut, writerNow());

    expect(writerFields($id))->toMatchArray(['status' => 'suppressed', 'error_code' => 'consent_opted_out', 'attempts' => 2, 'sent_at' => null, 'last_attempt_at' => null]);
});

it('defers a queued delivery without a move, a count or a dispatched_at change (AC-77)', function () {
    $id = NotificationsSeed::delivery(['attempts' => 2]);

    writerSubject()->defer(writerRow($id), writerNow('2026-11-11 00:00:00.000'), writerNow());

    expect(writerFields($id))->toMatchArray([
        'status' => 'queued',
        'attempts' => 2,
        'next_attempt_at' => '2026-11-11 00:00:00.000',
        'dispatched_at' => NotificationsSeed::NOW,
        'updated_at' => '2026-11-10 12:00:00.000',
    ]);
});

it('schedules a retry with the attempt counted, the code kept and dispatched_at left alone (AC-75, AC-116)', function () {
    $id = NotificationsSeed::delivery();

    writerSubject()->scheduleRetry(writerRow($id), 'driver_error', 'timed out', 'log', writerNow('2026-11-10 12:01:00.000'), writerNow());

    expect(writerFields($id))->toMatchArray([
        'status' => 'queued',
        'attempts' => 1,
        'error_code' => 'driver_error',
        'error' => 'timed out',
        'provider' => 'log',
        'last_attempt_at' => '2026-11-10 12:00:00.000',
        'next_attempt_at' => '2026-11-10 12:01:00.000',
        'dispatched_at' => NotificationsSeed::NOW,
    ]);
});

it('retries a failed delivery from one clock value, errors cleared, attempts restarted (AC-79)', function () {
    $id = NotificationsSeed::delivery(['status' => 'failed', 'attempts' => 5, 'error_code' => 'max_attempts_exceeded', 'error' => 'driver_error', 'next_attempt_at' => null, 'dispatched_at' => null]);

    writerSubject()->retryFromFailed(writerRow($id), writerNow());

    expect(writerFields($id))->toMatchArray([
        'status' => 'queued',
        'attempts' => 0,
        'error_code' => null,
        'error' => null,
        'next_attempt_at' => '2026-11-10 12:00:00.000',
        'dispatched_at' => '2026-11-10 12:00:00.000',
    ]);
});

it('sets dispatched_at alone for the dispatcher (AC-116)', function () {
    $id = NotificationsSeed::delivery(['attempts' => 1, 'error_code' => 'driver_error']);

    writerSubject()->markDispatched($id, writerNow());

    expect(writerFields($id))->toMatchArray([
        'status' => 'queued',
        'attempts' => 1,
        'error_code' => 'driver_error',
        'next_attempt_at' => NotificationsSeed::NOW,
        'dispatched_at' => '2026-11-10 12:00:00.000',
    ]);
});

it('moves sent to delivered or bounced through the internal operation, and refuses it from queued (AC-71)', function () {
    $delivered = NotificationsSeed::delivery(['status' => 'sent', 'attempts' => 1]);
    $bounced = NotificationsSeed::delivery(['status' => 'sent', 'attempts' => 1]);
    $queued = NotificationsSeed::delivery();

    writerSubject()->recordProviderOutcome(writerRow($delivered), DeliveryStatus::Delivered, writerNow());
    writerSubject()->recordProviderOutcome(writerRow($bounced), DeliveryStatus::Bounced, writerNow());

    expect(writerFields($delivered))->toMatchArray(['status' => 'delivered', 'delivered_at' => '2026-11-10 12:00:00.000'])
        ->and(writerFields($bounced))->toMatchArray(['status' => 'bounced', 'delivered_at' => null]);

    $before = writerFields($queued);

    NotificationsRefusals::expect(NotificationRefusal::InvalidTransition, fn () => writerSubject()->recordProviderOutcome(writerRow($queued), DeliveryStatus::Delivered, writerNow()));

    expect(writerFields($queued))->toBe($before)
        ->and(fn () => writerSubject()->recordProviderOutcome(writerRow($delivered), DeliveryStatus::Failed, writerNow()))->toThrow(InvalidArgumentException::class);
});

it('refuses every move out of a terminal or wrong status, writing nothing (AC-70)', function (string $from, string $method) {
    $id = NotificationsSeed::delivery(['status' => $from, 'channel' => 'in_app', 'recipient_type' => 'employee', 'category' => 'system', 'recipient' => null]);
    $before = writerFields($id);
    $writer = writerSubject();
    $now = writerNow();

    $move = match ($method) {
        'markSent' => fn () => $writer->markSent(writerRow($id), 'log', null, $now),
        'markDelivered' => fn () => $writer->markDelivered(writerRow($id), $now),
        'markFailed' => fn () => $writer->markFailed(writerRow($id), 'x', null, true, null, $now),
        'markSuppressed' => fn () => $writer->markSuppressed(writerRow($id), NotificationRefusal::ConsentMissing, $now),
        'markExpired' => fn () => $writer->markExpired(writerRow($id), $now),
        'retryFromFailed' => fn () => $writer->retryFromFailed(writerRow($id), $now),
        'defer' => fn () => $writer->defer(writerRow($id), $now, $now),
        'scheduleRetry' => fn () => $writer->scheduleRetry(writerRow($id), 'x', null, 'log', $now, $now),
        default => throw new InvalidArgumentException($method),
    };

    NotificationsRefusals::expect(NotificationRefusal::InvalidTransition, $move);

    expect(writerFields($id))->toBe($before);
})->with(function () {
    foreach (['delivered', 'bounced', 'suppressed'] as $from) {
        foreach (['markSent', 'markDelivered', 'markFailed', 'markSuppressed', 'markExpired', 'retryFromFailed', 'defer', 'scheduleRetry'] as $method) {
            yield "{$from} / {$method}" => [$from, $method];
        }
    }

    // `sent` may become delivered (the provider callback), so that one pair is legal.
    foreach (['markSent', 'markFailed', 'markSuppressed', 'markExpired', 'retryFromFailed', 'defer', 'scheduleRetry'] as $method) {
        yield "sent / {$method}" => ['sent', $method];
    }

    // `failed` goes back to queued by the retry alone.
    foreach (['markSent', 'markDelivered', 'markFailed', 'markSuppressed', 'markExpired', 'defer', 'scheduleRetry'] as $method) {
        yield "failed / {$method}" => ['failed', $method];
    }
});

it('moves queued to failed with error_code expired, no attempt counted and the error cleared (T-040b C-2)', function () {
    $id = NotificationsSeed::delivery(['attempts' => 2, 'error_code' => 'driver_error', 'error' => 'earlier']);

    writerSubject()->markExpired(writerRow($id), writerNow());

    $row = writerFields($id);

    expect($row['status'])->toBe('failed')
        ->and($row['error_code'])->toBe('expired')
        ->and($row['error'])->toBeNull()
        ->and($row['attempts'])->toBe(2)
        ->and($row['last_attempt_at'])->toBeNull()
        ->and($row['updated_at'])->toBe('2026-11-10 12:00:00.000');
});

it('expires a queued row whose stored channel it cannot read, because the move uses a fixed channel (T-040b C-2)', function () {
    $id = NotificationsSeed::delivery(['channel' => 'carrier_pigeon']);

    writerSubject()->markExpired(writerRow($id), writerNow());

    expect(writerFields($id)['status'])->toBe('failed')
        ->and(writerFields($id)['error_code'])->toBe('expired');
});

it('deletes only the given purgeable ids and reports how many went (T-040b C-1)', function () {
    $gone = NotificationsSeed::delivery(['status' => 'delivered']);
    $alsoGone = NotificationsSeed::delivery(['status' => 'failed']);
    $kept = NotificationsSeed::delivery(['status' => 'delivered']);

    expect(writerSubject()->deletePurgeable([$gone, $alsoGone]))->toBe(2)
        ->and(NotificationsSeed::connection()->table('deliveries')->pluck('id')->map(fn ($id) => (int) $id)->all())->toBe([$kept])
        ->and(writerSubject()->deletePurgeable([]))->toBe(0);
});

it('never deletes a queued row or one of an unknown status, even when handed its id (T-040b C-1)', function () {
    $queued = NotificationsSeed::delivery(['status' => 'queued']);
    $unknown = NotificationsSeed::delivery(['status' => 'archived']);

    expect(writerSubject()->deletePurgeable([$queued, $unknown]))->toBe(0)
        ->and(NotificationsSeed::connection()->table('deliveries')->count())->toBe(2);
});
