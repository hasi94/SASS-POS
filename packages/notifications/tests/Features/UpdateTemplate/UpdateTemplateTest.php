<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\UpdateTemplate;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\UpdateTemplate\UpdateTemplate;
use Flexipos\Notifications\Features\UpdateTemplate\UpdateTemplateHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 12 - updating a template (AC-30 to AC-35, AC-103, AC-118)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 11:00:00.000'));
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
function updateTemplate(string $id, array $fields, ?string $actorId): void
{
    /** @var UpdateTemplateHandler $handler */
    $handler = app(UpdateTemplateHandler::class);

    $handler->handle(new UpdateTemplate($id, $fields, $actorId));
}

it('changes the named content, keeps identity and state, and writes one audit row, compared whole (AC-35, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::template('order.receipt', 'email', 'en');

    updateTemplate($id, ['subject' => 'Receipt for {{name}}', 'body' => 'Thanks, {{name}}!'], $actor);

    expect(NotificationsSeed::row('notification_templates', $id))->toMatchArray([
        'key' => 'order.receipt',
        'channel' => 'email',
        'locale' => 'en',
        'subject' => 'Receipt for {{name}}',
        'body' => 'Thanks, {{name}}!',
        'is_active' => 1,
        'created_at' => NotificationsSeed::NOW,
        'updated_at' => '2026-11-10 11:00:00.000',
    ]);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_template_updated',
        'subject_type' => 'notification_template',
        'subject_id' => $id,
    ])->and($audit['before']['subject'])->toBe('Hello {{name}}')
        ->and($audit['after']['subject'])->toBe('Receipt for {{name}}')
        ->and($audit['before']['body'])->toBe('Dear {{name}}, thank you.')
        ->and($audit['after']['body'])->toBe('Thanks, {{name}}!')
        ->and($audit['changed_fields'])->toContain('body');
});

it('refuses key, channel, locale and every other key as not_updatable_here, naming all of them (AC-35, AC-118)', function () {
    $id = NotificationsSeed::template();

    $refused = NotificationsRefusals::expect(NotificationRefusal::NotUpdatableHere, fn () => updateTemplate($id, [
        'key' => 'x', 'channel' => 'sms', 'locale' => 'fr', 'id' => 'x', 'plugin_name' => 'p', 'created_at' => 'x', 'is_active' => false, 'bogus' => 1, 'body' => 'ok {{name}}',
    ], NotificationsSeed::admin()));

    expect($refused->context['fields'])->toBe(['key', 'channel', 'locale', 'id', 'plugin_name', 'created_at', 'is_active', 'bogus'])
        ->and(NotificationsSeed::row('notification_templates', $id)['body'])->toBe('Dear {{name}}, thank you.')
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('re-validates the stored and the supplied values together (AC-35)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::template();

    // Dropping a variable the stored subject and body still use.
    $refused = NotificationsRefusals::expect(NotificationRefusal::UndeclaredVariable, fn () => updateTemplate($id, ['variables' => ['other' => ['type' => 'string']]], $actor));
    expect($refused->context['names'])->toBe(['name']);

    // A new body using a name the stored map does not declare.
    NotificationsRefusals::expect(NotificationRefusal::UndeclaredVariable, fn () => updateTemplate($id, ['body' => 'Hi {{name}} {{extra}}'], $actor));

    // Replacing the map and the text together is fine.
    updateTemplate($id, ['subject' => 'S {{city}}', 'body' => 'B {{city}}', 'variables' => ['city' => ['type' => 'string', 'max_length' => 50]]], $actor);

    $variables = json_decode((string) NotificationsSeed::row('notification_templates', $id)['variables'], true);

    expect($variables)->toBe(['city' => ['type' => 'string', 'required' => true, 'max_length' => 50]])
        ->and(NotificationsSeed::audit())->toHaveCount(1);
});

it('validates a subject against the channel the template already has (AC-30)', function () {
    $actor = NotificationsSeed::admin();
    $sms = NotificationsSeed::template('note', 'sms', 'en', ['subject' => null, 'body' => 'Hi {{name}}']);
    $email = NotificationsSeed::template('note', 'email', 'en');

    NotificationsRefusals::expect(NotificationRefusal::SubjectNotSupported, fn () => updateTemplate($sms, ['subject' => 'x'], $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => updateTemplate($email, ['subject' => null], $actor));
});

it('refuses an empty body of changes and a missing template, writing nothing', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::template();

    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => updateTemplate($id, [], $actor));
    NotificationsRefusals::expect(NotificationRefusal::TemplateNotFound, fn () => updateTemplate(NotificationsSeed::ulid(), ['body' => 'x'], $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => updateTemplate('nope', ['body' => 'x'], $actor));

    expect(NotificationsSeed::audit())->toBe([]);
});

it('may change an inactive template, which stays inactive (AC-36)', function () {
    $id = NotificationsSeed::template('order.receipt', 'email', 'en', ['is_active' => false]);

    updateTemplate($id, ['body' => 'New {{name}}'], NotificationsSeed::admin());

    expect(NotificationsSeed::row('notification_templates', $id))->toMatchArray(['is_active' => 0, 'body' => 'New {{name}}']);
});
