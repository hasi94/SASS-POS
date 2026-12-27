<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\CreateTemplate;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\CreateTemplate\CreateTemplate;
use Flexipos\Notifications\Features\CreateTemplate\CreateTemplateHandler;
use Flexipos\Notifications\Features\CreateTemplate\CreateTemplateResult;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Templates\TemplateRows;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 12 - creating a template (AC-26 to AC-34, AC-103, AC-118)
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
function createTemplate(array $fields, ?string $actorId): CreateTemplateResult
{
    /** @var CreateTemplateHandler $handler */
    $handler = app(CreateTemplateHandler::class);

    return $handler->handle(new CreateTemplate($fields, $actorId));
}

/**
 * @return array<string, mixed>
 */
function validTemplate(string $key = 'order.receipt', string $channel = 'email', string $locale = 'en'): array
{
    return [
        'key' => $key,
        'channel' => $channel,
        'locale' => $locale,
        'subject' => $channel === 'email' || $channel === 'in_app' ? 'Hello {{name}}' : null,
        'body' => "  Dear {{ name }},\n thank you.  ",
        'variables' => ['name' => ['type' => 'string']],
    ];
}

it('creates an active, plugin-less template with every default and one audit row, compared whole (AC-26, AC-103)', function () {
    $actor = NotificationsSeed::admin();

    $result = createTemplate(validTemplate(), $actor);

    $row = NotificationsSeed::row('notification_templates', $result->templateId);

    expect($result->templateId)->toMatch('/\A[0-9A-Z]{26}\z/')
        ->and($row)->toMatchArray([
            'id' => $result->templateId,
            'key' => 'order.receipt',
            'channel' => 'email',
            'locale' => 'en',
            'subject' => 'Hello {{name}}',
            'body' => "  Dear {{ name }},\n thank you.  ",
            'is_active' => 1,
            'plugin_name' => null,
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
        ])->and(json_decode((string) $row['variables'], true))->toBe(['name' => ['type' => 'string', 'required' => true, 'max_length' => 200]]);

    expect(NotificationsSeed::onlyAuditRow())->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_template_created',
        'subject_type' => 'notification_template',
        'subject_id' => $result->templateId,
        'before' => null,
        'after' => [
            'id' => $result->templateId,
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
            'key' => 'order.receipt',
            'channel' => 'email',
            'locale' => 'en',
            'subject' => 'Hello {{name}}',
            'body' => "  Dear {{ name }},\n thank you.  ",
            'variables' => ['name' => ['type' => 'string', 'required' => true, 'max_length' => 200]],
            'is_active' => true,
            'plugin_name' => null,
        ],
    ]);
});

it('creates an inactive template when the body says so, and a template with no variables stored as an object (AC-26)', function () {
    $fields = ['key' => 'plain.note', 'channel' => 'sms', 'locale' => 'en-GB', 'subject' => null, 'body' => 'No placeholders here.', 'variables' => [], 'is_active' => false];

    $id = createTemplate($fields, NotificationsSeed::admin())->templateId;

    expect(NotificationsSeed::row('notification_templates', $id))->toMatchArray(['is_active' => 0, 'variables' => '{}', 'locale' => 'en-GB', 'subject' => null]);
});

it('refuses a duplicate key, channel and locale, naming the existing id, writing nothing (AC-26)', function () {
    $actor = NotificationsSeed::admin();
    $existing = NotificationsSeed::template('order.receipt', 'email', 'en');

    $refused = NotificationsRefusals::expect(NotificationRefusal::TemplateExists, fn () => createTemplate(validTemplate(), $actor));

    expect($refused->context)->toBe(['holder' => $existing])
        ->and(NotificationsSeed::connection()->table('notification_templates')->count())->toBe(1)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('allows the same key on another channel or locale (AC-26)', function () {
    $actor = NotificationsSeed::admin();
    NotificationsSeed::template('order.receipt', 'email', 'en');

    createTemplate(validTemplate('order.receipt', 'email', 'fr'), $actor);
    createTemplate(validTemplate('order.receipt', 'in_app', 'en'), $actor);
    createTemplate(array_merge(validTemplate('order.receipt', 'sms', 'en'), ['body' => 'Hi {{name}}']), $actor);

    expect(NotificationsSeed::connection()->table('notification_templates')->count())->toBe(4);
});

it('maps the unique-index backstop to template_exists and re-reads the holder under a lock (AC-26)', function () {
    $actor = NotificationsSeed::admin();
    $existing = NotificationsSeed::template('order.receipt', 'email', 'en');

    app()->instance(TemplateRows::class, new class(app(TenantConnection::class)) extends TemplateRows
    {
        public function byKeyForUpdate(string $key, string $channel, string $locale): ?object
        {
            static $calls = 0;

            return $calls++ === 0 ? null : parent::byKeyForUpdate($key, $channel, $locale);
        }
    });

    $refused = NotificationsRefusals::expect(NotificationRefusal::TemplateExists, fn () => createTemplate(validTemplate(), $actor));

    expect($refused->context)->toBe(['holder' => $existing])
        ->and(NotificationsSeed::connection()->table('notification_templates')->count())->toBe(1)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('refuses every malformed body whole, writing nothing (AC-27 to AC-34)', function (array $override, NotificationRefusal $reason, ?string $field) {
    $refused = NotificationsRefusals::expect($reason, fn () => createTemplate(array_merge(validTemplate(), $override), NotificationsSeed::admin()));

    expect($refused->field)->toBe($field)
        ->and(NotificationsSeed::connection()->table('notification_templates')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
})->with([
    'a key with a capital' => [['key' => 'Welcome'], NotificationRefusal::Validation, 'key'],
    'a key with a trailing space' => [['key' => 'welcome '], NotificationRefusal::Validation, 'key'],
    'webhook' => [['channel' => 'webhook'], NotificationRefusal::ChannelNotSupported, 'channel'],
    'an unknown channel' => [['channel' => 'fax'], NotificationRefusal::Validation, 'channel'],
    'a bad locale' => [['locale' => 'EN'], NotificationRefusal::Validation, 'locale'],
    'no subject for e-mail' => [['subject' => null], NotificationRefusal::Validation, 'subject'],
    'a subject for sms' => [['channel' => 'sms', 'subject' => 'x'], NotificationRefusal::SubjectNotSupported, 'subject'],
    'a malformed placeholder' => [['body' => 'Hi {{{name}}}'], NotificationRefusal::MalformedPlaceholder, 'body'],
    'an undeclared variable' => [['body' => 'Hi {{name}} {{other}}'], NotificationRefusal::UndeclaredVariable, 'variables'],
    'an unknown type' => [['variables' => ['name' => ['type' => 'blob']]], NotificationRefusal::Validation, 'variables'],
    'an over-long sms body' => [['channel' => 'sms', 'subject' => null, 'body' => str_repeat('x', 1601), 'variables' => []], NotificationRefusal::Validation, 'body'],
    'a plugin name' => [['plugin_name' => 'x'], NotificationRefusal::Validation, null],
    'an id' => [['id' => 'x'], NotificationRefusal::Validation, null],
    'is_active as text' => [['is_active' => 'true'], NotificationRefusal::Validation, 'is_active'],
]);
