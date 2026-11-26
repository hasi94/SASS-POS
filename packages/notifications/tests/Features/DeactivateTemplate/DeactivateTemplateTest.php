<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\DeactivateTemplate;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\DeactivateTemplate\DeactivateTemplate;
use Flexipos\Notifications\Features\DeactivateTemplate\DeactivateTemplateHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 12 - deactivating a template (AC-36, AC-103, AC-118)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 12:30:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function deactivateTemplate(string $id, ?string $actorId): void
{
    /** @var DeactivateTemplateHandler $handler */
    $handler = app(DeactivateTemplateHandler::class);

    $handler->handle(new DeactivateTemplate($id, $actorId));
}

it('deactivates a template, leaving it readable and its content untouched, with one audit row (AC-36, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::template();
    $before = NotificationsSeed::row('notification_templates', $id);

    deactivateTemplate($id, $actor);

    $after = NotificationsSeed::row('notification_templates', $id);

    expect($after)->toMatchArray([
        'is_active' => 0,
        'subject' => $before['subject'],
        'body' => $before['body'],
        'variables' => $before['variables'],
        'updated_at' => '2026-11-10 12:30:00.000',
    ]);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_template_deactivated',
        'subject_type' => 'notification_template',
        'subject_id' => $id,
    ])->and($audit['before']['is_active'])->toBeTrue()
        ->and($audit['after']['is_active'])->toBeFalse();
});

it('refuses deactivating twice as already_inactive, and a missing template (AC-36, AC-118)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::template();

    deactivateTemplate($id, $actor);

    NotificationsRefusals::expect(NotificationRefusal::AlreadyInactive, fn () => deactivateTemplate($id, $actor));
    NotificationsRefusals::expect(NotificationRefusal::TemplateNotFound, fn () => deactivateTemplate(NotificationsSeed::ulid(), $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => deactivateTemplate('nope', $actor));

    expect(NotificationsSeed::audit())->toHaveCount(1);
});
