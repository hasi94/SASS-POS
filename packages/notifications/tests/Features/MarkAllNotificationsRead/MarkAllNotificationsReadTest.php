<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\MarkAllNotificationsRead;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\MarkAllNotificationsRead\MarkAllNotificationsRead;
use Flexipos\Notifications\Features\MarkAllNotificationsRead\MarkAllNotificationsReadHandler;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040b plan step 22 - marking the whole inbox read (B2)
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

function markEverything(?string $actor): int
{
    /** @var MarkAllNotificationsReadHandler $handler */
    $handler = app(MarkAllNotificationsReadHandler::class);

    return $handler->handle(new MarkAllNotificationsRead($actor))->marked;
}

function markAllReader(string $code = 'sweeper'): string
{
    return NotificationsSeed::actor($code, NotificationsPermissions::INBOX_READ);
}

it('marks only the actor\'s unread rows and returns how many it changed (B2)', function () {
    $me = markAllReader();
    $other = NotificationsSeed::employee('bystander');

    $a = NotificationsSeed::notification($me);
    $b = NotificationsSeed::notification($me);
    $alreadyRead = NotificationsSeed::notification($me, ['read_at' => '2026-11-10 08:00:00.000', 'updated_at' => '2026-11-10 08:00:00.000']);
    $theirs = NotificationsSeed::notification($other);

    $beforeRead = NotificationsSeed::row('notifications', $alreadyRead);
    $beforeTheirs = NotificationsSeed::row('notifications', $theirs);

    expect(markEverything($me))->toBe(2)
        ->and(NotificationsSeed::row('notifications', $a)['read_at'])->toBe('2026-11-10 12:00:00.000')
        ->and(NotificationsSeed::row('notifications', $b)['read_at'])->toBe('2026-11-10 12:00:00.000')
        ->and(NotificationsSeed::row('notifications', $alreadyRead))->toBe($beforeRead)
        ->and(NotificationsSeed::row('notifications', $theirs))->toBe($beforeTheirs);
});

it('returns zero for an empty or fully read inbox, and a second call changes nothing (B2)', function () {
    $me = markAllReader();

    expect(markEverything($me))->toBe(0);

    NotificationsSeed::notification($me);

    expect(markEverything($me))->toBe(1)
        ->and(markEverything($me))->toBe(0);
});

it('is a single statement, with no read before it and no audit row after it (B2, C-9)', function () {
    $me = markAllReader();
    NotificationsSeed::notification($me);

    $sql = [];
    NotificationsSeed::connection()->listen(static function ($query) use (&$sql): void {
        if (preg_match('/\bnotifications\b/i', $query->sql) === 1) {
            $sql[] = strtolower((string) strtok(ltrim($query->sql), ' '));
        }
    });

    markEverything($me);

    expect($sql)->toBe(['update'])
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('refuses a caller without inbox.read, a null actor and every other key, and changes nothing (AC-104)', function () {
    $owner = markAllReader('owner');
    $id = NotificationsSeed::notification($owner);
    $others = array_values(array_diff(NotificationsPermissions::KEYS, [NotificationsPermissions::INBOX_READ]));

    foreach ([NotificationsSeed::nobody(), NotificationsSeed::actor('others', ...$others), null] as $actor) {
        NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => markEverything($actor));
    }

    expect(NotificationsSeed::row('notifications', $id)['read_at'])->toBeNull();
});
