<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\ActivateTemplate;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\ActivateTemplate\ActivateTemplate;
use Flexipos\Notifications\Features\ActivateTemplate\ActivateTemplateHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 12 - activating a template (AC-36, AC-103, AC-118)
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

function activateTemplate(string $id, ?string $actorId): void
{
    /** @var ActivateTemplateHandler $handler */
    $handler = app(ActivateTemplateHandler::class);

    $handler->handle(new ActivateTemplate($id, $actorId));
}

it('reactivates an inactive template and writes one audit row, compared whole (AC-36, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::template('order.receipt', 'email', 'en', ['is_active' => false]);

    activateTemplate($id, $actor);

    expect(NotificationsSeed::row('notification_templates', $id))->toMatchArray(['is_active' => 1, 'updated_at' => '2026-11-10 12:00:00.000']);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_template_activated',
        'subject_type' => 'notification_template',
        'subject_id' => $id,
    ])->and($audit['before']['is_active'])->toBeFalse()
        ->and($audit['after']['is_active'])->toBeTrue();
});

it('refuses an already active template and a missing one, writing nothing (AC-118)', function () {
    $actor = NotificationsSeed::admin();
    $active = NotificationsSeed::template();

    NotificationsRefusals::expect(NotificationRefusal::AlreadyActive, fn () => activateTemplate($active, $actor));
    NotificationsRefusals::expect(NotificationRefusal::TemplateNotFound, fn () => activateTemplate(NotificationsSeed::ulid(), $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => activateTemplate('nope', $actor));

    expect(NotificationsSeed::audit())->toBe([]);
});
