<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\ListTemplates;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Features\ListTemplates\ListTemplates;
use Flexipos\Notifications\Features\ListTemplates\ListTemplatesHandler;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 12 - listing templates (AC-37)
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
 * @param  array<string, mixed>  $filters
 */
function listTemplates(?string $actorId, array $filters = [], mixed $limit = null, mixed $cursor = null): Page
{
    /** @var ListTemplatesHandler $handler */
    $handler = app(ListTemplatesHandler::class);

    return $handler->handle(new ListTemplates($filters, $limit, $cursor, $actorId));
}

function templatesViewer(): string
{
    return NotificationsSeed::actor('viewer', 'notifications.templates.view');
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<string>
 */
function templateTriples(array $rows): array
{
    return array_map(static fn (array $row): string => $row['key'].'/'.$row['channel'].'/'.$row['locale'], $rows);
}

it('orders by key, then channel, then locale, and returns the full projection (AC-37)', function () {
    $viewer = templatesViewer();
    NotificationsSeed::template('b.note', 'sms', 'en', ['subject' => null]);
    NotificationsSeed::template('a.note', 'sms', 'fr', ['subject' => null]);
    NotificationsSeed::template('a.note', 'email', 'en');
    NotificationsSeed::template('a.note', 'sms', 'en', ['subject' => null]);

    $page = listTemplates($viewer);

    expect(templateTriples($page->rows))->toBe(['a.note/email/en', 'a.note/sms/en', 'a.note/sms/fr', 'b.note/sms/en'])
        ->and(array_keys($page->rows[0]))->toBe(['id', 'created_at', 'updated_at', 'key', 'channel', 'locale', 'subject', 'body', 'variables', 'is_active', 'plugin_name'])
        ->and($page->rows[0]['variables'])->toBe(['name' => ['type' => 'string', 'required' => true, 'max_length' => 200]])
        ->and($page->rows[0]['is_active'])->toBeTrue();
});

it('filters by key prefix, channel, locale and is_active (AC-37)', function () {
    $viewer = templatesViewer();
    NotificationsSeed::template('order.receipt', 'email', 'en');
    NotificationsSeed::template('order.refund', 'email', 'fr', ['is_active' => false]);
    NotificationsSeed::template('stock.low', 'in_app', 'en');

    expect(templateTriples(listTemplates($viewer, ['key' => 'order.'])->rows))->toBe(['order.receipt/email/en', 'order.refund/email/fr'])
        ->and(templateTriples(listTemplates($viewer, ['key' => 'order.ref'])->rows))->toBe(['order.refund/email/fr'])
        ->and(templateTriples(listTemplates($viewer, ['channel' => 'in_app'])->rows))->toBe(['stock.low/in_app/en'])
        ->and(templateTriples(listTemplates($viewer, ['locale' => 'fr'])->rows))->toBe(['order.refund/email/fr'])
        ->and(templateTriples(listTemplates($viewer, ['is_active' => false])->rows))->toBe(['order.refund/email/fr'])
        ->and(templateTriples(listTemplates($viewer, ['key' => 'order.', 'channel' => 'email', 'is_active' => true])->rows))->toBe(['order.receipt/email/en']);
});

it('treats the underscore in a prefix as a literal, not as "any one character" (AC-37)', function () {
    $viewer = templatesViewer();
    NotificationsSeed::template('a_b', 'email', 'en');
    NotificationsSeed::template('axb', 'email', 'en');
    NotificationsSeed::template('a.b', 'email', 'en');

    expect(templateTriples(listTemplates($viewer, ['key' => 'a_'])->rows))->toBe(['a_b/email/en']);
});

it('refuses a filter value it would have to coerce or that no key can hold (AC-13, AC-27)', function (array $filters) {
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => listTemplates(templatesViewer(), $filters), json_encode($filters));
})->with([
    'a prefix with a capital' => [['key' => 'Order']],
    'a prefix with a wildcard' => [['key' => 'order%']],
    'a prefix with a backslash' => [['key' => 'a\\b']],
    'an empty prefix' => [['key' => '']],
    'an over-long prefix' => [['key' => str_repeat('a', 81)]],
    'a channel in the wrong case' => [['channel' => 'Email']],
    'a locale in the wrong case' => [['locale' => 'EN']],
    'is_active as text' => [['is_active' => 'true']],
    'an unknown filter' => [['bogus' => 'x']],
]);

it('pages by default 25 and refuses 0, 101 and a numeric string as the limit (AC-37)', function () {
    $viewer = templatesViewer();

    for ($i = 1; $i <= 30; $i++) {
        NotificationsSeed::template(sprintf('t.%02d', $i), 'email', 'en');
    }

    $first = listTemplates($viewer);
    $second = listTemplates($viewer, [], null, $first->nextCursor);

    expect($first->rows)->toHaveCount(25)
        ->and($first->nextCursor)->not->toBeNull()
        ->and($second->rows)->toHaveCount(5)
        ->and($second->nextCursor)->toBeNull()
        ->and($first->rows[24]['key'])->toBe('t.25')
        ->and($second->rows[0]['key'])->toBe('t.26')
        ->and(listTemplates($viewer, [], 100)->rows)->toHaveCount(30);

    foreach ([0, 101, '5', 2.0, -1] as $bad) {
        NotificationsRefusals::expect(NotificationRefusal::PageSizeInvalid, fn () => listTemplates($viewer, [], $bad));
    }

    NotificationsRefusals::expect(NotificationRefusal::CursorInvalid, fn () => listTemplates($viewer, [], 2, 'not-a-cursor'));
});

it('pages across a key that repeats over channels and locales without skipping or repeating (AC-37)', function () {
    $viewer = templatesViewer();
    NotificationsSeed::template('a.note', 'email', 'en');
    NotificationsSeed::template('a.note', 'email', 'fr');
    NotificationsSeed::template('a.note', 'sms', 'en', ['subject' => null]);
    NotificationsSeed::template('b.note', 'email', 'en');

    $seen = [];
    $cursor = null;

    do {
        $page = listTemplates($viewer, [], 1, $cursor);
        $seen = array_merge($seen, templateTriples($page->rows));
        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toBe(['a.note/email/en', 'a.note/email/fr', 'a.note/sms/en', 'b.note/email/en']);
});
