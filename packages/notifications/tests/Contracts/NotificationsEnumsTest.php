<?php

namespace Flexipos\Notifications\Tests\Contracts;

use BackedEnum;
use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryLinkRefusal;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\Priority;
use Flexipos\Contracts\Notifications\RecipientType;
use Flexipos\Contracts\Notifications\SendOutcome;

/*
|--------------------------------------------------------------------------
| The closed vocabularies (T-040 plan step 4, Ruling 2)
|--------------------------------------------------------------------------
|
| Pure: no database, no container. Values are compared as strings in
| declaration order, so a reordered or renamed case is a red test.
*/

/**
 * @param  list<BackedEnum>  $cases
 * @return list<string>
 */
function notificationsEnumValues(array $cases): array
{
    return array_map(static fn (BackedEnum $case): string => (string) $case->value, $cases);
}

it('has exactly the six channels', function () {
    expect(notificationsEnumValues(Channel::cases()))->toBe(['email', 'sms', 'in_app', 'whatsapp', 'push', 'webhook']);
});

it('says which channels can be sent and which are outbound', function (Channel $channel, bool $sendable, bool $outbound) {
    expect($channel->isSendable())->toBe($sendable)
        ->and($channel->isOutbound())->toBe($outbound);
})->with([
    'email' => [Channel::Email, true, true],
    'sms' => [Channel::Sms, true, true],
    'whatsapp' => [Channel::Whatsapp, true, true],
    'push' => [Channel::Push, true, true],
    'in_app is sendable but not outbound' => [Channel::InApp, true, false],
    'webhook is outbound but not sendable (D-3)' => [Channel::Webhook, false, true],
]);

it('has exactly the three categories, the two recipient types and the three priorities', function () {
    expect(notificationsEnumValues(Category::cases()))->toBe(['transactional', 'marketing', 'system'])
        ->and(notificationsEnumValues(RecipientType::cases()))->toBe(['employee', 'customer'])
        ->and(notificationsEnumValues(Priority::cases()))->toBe(['low', 'normal', 'high']);
});

it('has exactly the six delivery statuses, suppressed included (D-19)', function () {
    expect(notificationsEnumValues(DeliveryStatus::cases()))
        ->toBe(['queued', 'sent', 'delivered', 'failed', 'bounced', 'suppressed']);
});

it('has exactly the three send outcomes', function () {
    expect(notificationsEnumValues(SendOutcome::cases()))
        ->toBe(['accepted', 'transient_failure', 'permanent_failure']);
});

it('keeps every enum value inside the width of its column', function () {
    $widest = 0;

    foreach ([Channel::cases(), Category::cases(), RecipientType::cases(), Priority::cases(), DeliveryStatus::cases()] as $cases) {
        foreach ($cases as $case) {
            $widest = max($widest, strlen((string) $case->value));
        }
    }

    expect($widest)->toBeLessThanOrEqual(30);
});

// ---- the refusal vocabulary ------------------------------------------------

/**
 * Every reason code the spec and the plan's section 0.2 name, written out.
 *
 * @return list<string>
 */
function notificationsSpecReasonCodes(): array
{
    return [
        // Shape and generic.
        'validation', 'idempotency_key_required', 'idempotency_key_conflict', 'channel_not_supported',
        'field_not_supported_for_channel', 'action_url_invalid', 'not_updatable_here', 'not_permitted',
        'page_size_invalid', 'cursor_invalid',
        // Providers, configs, secrets.
        'provider_not_available', 'channel_config_exists', 'channel_not_configurable', 'channel_already_active',
        'settings_invalid', 'secret_in_settings', 'credential_field_unknown', 'credential_field_missing',
        'credentials_not_supported', 'credentials_undecryptable', 'encryption_unavailable', 'config_active',
        'config_not_found', 'channel_not_configured', 'already_active', 'already_inactive',
        // Templates and rendering.
        'template_exists', 'template_not_found', 'template_inactive', 'subject_not_supported',
        'malformed_placeholder', 'undeclared_variable', 'missing_variable', 'unknown_variable',
        'invalid_variable', 'rendered_too_long',
        // Recipients and consent.
        'recipient_type_unsupported', 'channel_not_supported_for_recipient', 'category_not_allowed_for_recipient',
        'recipient_not_found', 'recipient_merged', 'recipient_inactive', 'recipient_not_eligible',
        'recipient_address_missing', 'recipient_address_invalid', 'consent_missing', 'consent_opted_out',
        // Delivery lifecycle.
        'invalid_transition', 'delivery_not_found', 'delivery_expired', 'driver_not_registered',
        'driver_error', 'max_attempts_exceeded', 'delivery_corrupt', 'expired',
        // The inbox (T-040b): a notification that is not the caller's own, or not there.
        'not_found',
    ];
}

it('names every reason code of the spec exactly once', function () {
    $values = notificationsEnumValues(NotificationRefusal::cases());
    $expected = notificationsSpecReasonCodes();

    expect(array_diff($expected, $values))->toBe([])
        ->and(array_diff($values, $expected))->toBe([])
        ->and(count($values))->toBe(count(array_unique($values)))
        ->and(count($expected))->toBe(count(array_unique($expected)));
});

it('carries the revision-2 reason codes', function (string $code) {
    expect(NotificationRefusal::tryFrom($code))->not->toBeNull();
})->with([
    'field_not_supported_for_channel',
    'encryption_unavailable',
    'channel_not_configurable',
    'not_updatable_here',
    'already_active',
    'already_inactive',
    'delivery_expired',
    'delivery_not_found',
]);

it('keeps the link reasons of T-040b out of this vocabulary', function () {
    $values = notificationsEnumValues(NotificationRefusal::cases());

    expect($values)->not->toContain('delivery_customer_mismatch')
        ->and($values)->not->toContain('delivery_channel_mismatch');
});

it('T-040b: the link refusals are their own closed enum of exactly three codes, snake_case', function () {
    $values = array_map(static fn (DeliveryLinkRefusal $case): string => $case->value, DeliveryLinkRefusal::cases());

    expect($values)->toBe(['delivery_not_found', 'delivery_customer_mismatch', 'delivery_channel_mismatch']);

    foreach ($values as $value) {
        expect(preg_match('/\A[a-z][a-z_]*\z/', $value))->toBe(1);
    }
});

it('keeps every reason code snake_case and inside the error_code column width', function () {
    foreach (NotificationRefusal::cases() as $case) {
        expect(preg_match('/\A[a-z][a-z_]*\z/', $case->value))->toBe(1)
            ->and(strlen($case->value))->toBeLessThanOrEqual(50);
    }
});
