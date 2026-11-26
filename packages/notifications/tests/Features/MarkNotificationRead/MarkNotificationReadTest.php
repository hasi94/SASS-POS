<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\MarkNotificationRead;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\MarkNotificationRead\MarkNotificationRead;
use Flexipos\Notifications\Features\MarkNotificationRead\MarkNotificationReadHandler;
use Flexipos\Notifications\Features\MarkNotificationRead\MarkNotificationReadResult;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040b plan step 22 - marking one notification read (B1, B2)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 12:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function markOne(?string $actor, mixed $id): MarkNotificationReadResult
{
    /** @var MarkNotificationReadHandler $handler */
    $handler = app(MarkNotificationReadHandler::class);

    return $handler->handle(new MarkNotificationRead($id, $actor));
}

function markReader(string $code = 'marker'): string
{
    return NotificationsSeed::actor($code, NotificationsPermissions::INBOX_READ);
}

/**
 * The statements that write the inbox table while the callback runs.
 *
 * @param  callable(): mixed  $operation
 * @return list<string>
 */
function inboxWrites(callable $operation): array
{
    $sql = [];
    NotificationsSeed::connection()->listen(static function ($query) use (&$sql): void {
        if (preg_match('/\A\s*(?:update|insert|delete)\b.*\bnotifications\b/is', $query->sql) === 1) {
            $sql[] = $query->sql;
        }
    });

    $operation();

    return $sql;
}

it('sets read_at to now once and returns the notification as read (B2)', function () {
    $me = markReader();
    $id = NotificationsSeed::notification($me);

    $result = markOne($me, $id);
    $row = NotificationsSeed::row('notifications', $id);

    expect($result->changed)->toBeTrue()
        ->and($result->notification['id'])->toBe($id)
        ->and($result->notification['read_at'])->toBe('2026-11-10 12:00:00.000')
        ->and($row['read_at'])->toBe('2026-11-10 12:00:00.000')
        ->and($row['updated_at'])->toBe('2026-11-10 12:00:00.000');
});

it('leaves an already read notification unchanged, succeeds, and writes nothing (B2)', function () {
    $me = markReader();
    $id = NotificationsSeed::notification($me, ['read_at' => '2026-11-10 09:30:00.000']);
    $before = NotificationsSeed::row('notifications', $id);

    $result = null;
    $writes = inboxWrites(function () use ($me, $id, &$result): void {
        $result = markOne($me, $id);
    });

    expect($writes)->toBe([])
        ->and($result?->changed)->toBeFalse()
        ->and($result?->notification['read_at'])->toBe('2026-11-10 09:30:00.000')
        ->and(NotificationsSeed::row('notifications', $id))->toBe($before);
});

it('a second call after the first does not move read_at (B2)', function () {
    $me = markReader();
    $id = NotificationsSeed::notification($me);

    markOne($me, $id);
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 13:00:00.000'));

    $again = markOne($me, $id);

    expect($again->changed)->toBeFalse()
        ->and(NotificationsSeed::row('notifications', $id)['read_at'])->toBe('2026-11-10 12:00:00.000');
});

it('answers another employee\'s notification and a missing one the same way, not_found, and touches nothing (B1)', function () {
    $me = markReader();
    $other = NotificationsSeed::employee('owner-of-it');
    $theirs = NotificationsSeed::notification($other);
    $before = NotificationsSeed::snapshot('notifications');

    $foreign = NotificationsRefusals::expect(NotificationRefusal::NotFound, fn () => markOne($me, $theirs));
    $missing = NotificationsRefusals::expect(NotificationRefusal::NotFound, fn () => markOne($me, NotificationsSeed::ulid()));

    expect($foreign->getMessage())->toBe($missing->getMessage())
        ->and($foreign->field)->toBe('notification_id')
        ->and($foreign->context)->toBe([])
        ->and(NotificationsSeed::snapshot('notifications'))->toBe($before);
});

it('refuses an id that is not a ULID as validation naming notification_id (C-10)', function (mixed $bad) {
    $refused = NotificationsRefusals::capture(fn () => markOne(markReader(), $bad));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('notification_id');
})->with([
    'null' => [null],
    'an integer' => [7],
    'short' => ['abc'],
    'a uuid' => ['3f2504e0-4f89-11d3-9a0c-0305e82c3301'],
    'a list' => [['x']],
]);

it('accepts a lower-case ULID the way every other id does (C-10)', function () {
    $me = markReader();
    $id = NotificationsSeed::notification($me);

    expect(markOne($me, strtolower($id))->changed)->toBeTrue();
});

it('writes no audit row for a read (B2)', function () {
    $me = markReader();
    markOne($me, NotificationsSeed::notification($me));

    expect(NotificationsSeed::audit())->toBe([]);
});

it('refuses a caller without inbox.read, a null actor and every other key, before any read (AC-104)', function () {
    $owner = markReader('owner');
    $id = NotificationsSeed::notification($owner);
    $others = array_values(array_diff(NotificationsPermissions::KEYS, [NotificationsPermissions::INBOX_READ]));

    $nobody = NotificationsSeed::nobody();

    foreach ([$nobody, NotificationsSeed::actor('others', ...$others), null] as $actor) {
        NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => markOne($actor, $id));
    }

    // Even a bad id is answered not_permitted first.
    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => markOne($nobody, 'not an id'));

    expect(NotificationsSeed::row('notifications', $id)['read_at'])->toBeNull();
});
