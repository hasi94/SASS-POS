<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\GetTemplate;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Features\GetTemplate\GetTemplate;
use Flexipos\Notifications\Features\GetTemplate\GetTemplateHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 12 - reading one template (AC-36, AC-104)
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
 * @return array<string, mixed>
 */
function getTemplate(string $id, ?string $actorId): array
{
    /** @var GetTemplateHandler $handler */
    $handler = app(GetTemplateHandler::class);

    return $handler->handle(new GetTemplate($id, $actorId));
}

it('returns the whole template, an inactive one included (AC-36)', function () {
    $viewer = NotificationsSeed::actor('viewer', 'notifications.templates.view');
    $id = NotificationsSeed::template('order.receipt', 'email', 'en', ['is_active' => false]);

    expect(getTemplate($id, $viewer))->toBe([
        'id' => $id,
        'created_at' => NotificationsSeed::NOW,
        'updated_at' => NotificationsSeed::NOW,
        'key' => 'order.receipt',
        'channel' => 'email',
        'locale' => 'en',
        'subject' => 'Hello {{name}}',
        'body' => 'Dear {{name}}, thank you.',
        'variables' => ['name' => ['type' => 'string', 'required' => true, 'max_length' => 200]],
        'is_active' => false,
        'plugin_name' => null,
    ]);
});

it('refuses a missing template and a malformed id', function () {
    $viewer = NotificationsSeed::actor('viewer', 'notifications.templates.view');

    NotificationsRefusals::expect(NotificationRefusal::TemplateNotFound, fn () => getTemplate(NotificationsSeed::ulid(), $viewer));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => getTemplate('nope', $viewer));
});
