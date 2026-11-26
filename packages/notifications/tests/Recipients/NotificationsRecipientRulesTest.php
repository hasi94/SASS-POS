<?php

namespace Flexipos\Notifications\Tests\Recipients;

use Flexipos\Contracts\Customers\CustomerContact;
use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\RecipientType;
use Flexipos\Notifications\Recipients\RecipientRules;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| Who may be messaged, how, and with what (T-040 plan step 8; AC-51 to
| AC-53, AC-67, AC-68)
|--------------------------------------------------------------------------
|
| Pure: the contracts' values go in, a refusal code comes out. The reads that
| produce those values are the sender's business, in a later step.
*/

const NOTIFICATIONS_RECIPIENT_ULID = '01JABCDEFGHJKMNPQRSTVWXYZ0';

function notificationsContact(bool $live = true, ?string $mergedIntoId = null, string $status = 'active', ?string $email = 'a@example.com', ?string $phone = '+94771234567'): CustomerContact
{
    return new CustomerContact(NOTIFICATIONS_RECIPIENT_ULID, $live, $mergedIntoId, $status, $email, $phone);
}

// ---- the type (AC-51, D-6) --------------------------------------------------

it('reads employee and customer, and refuses anything else as recipient_type_unsupported', function () {
    expect(RecipientRules::type('employee'))->toBe(RecipientType::Employee)
        ->and(RecipientRules::type('customer'))->toBe(RecipientType::Customer);

    foreach (['supplier', 'address', 'Customer', ' customer', 'a@example.com', '', "customer\n"] as $bad) {
        $refused = notificationsRecipientRefusalOf(fn () => RecipientRules::type($bad));

        expect($refused->reason)->toBe(NotificationRefusal::RecipientTypeUnsupported)
            ->and($refused->field)->toBe('recipient_type');
    }
});

// ---- channel and category compatibility (AC-52, AC-53) ---------------------

it('allows exactly the recipient, channel and category combinations the spec lists', function (RecipientType $type, Channel $channel, Category $category, ?NotificationRefusal $expected) {
    expect(RecipientRules::compatibility($type, $channel, $category))->toBe($expected);
})->with(function () {
    $channelRefusal = NotificationRefusal::ChannelNotSupportedForRecipient;
    $categoryRefusal = NotificationRefusal::CategoryNotAllowedForRecipient;

    foreach (Channel::cases() as $channel) {
        if (! $channel->isSendable()) {
            continue;
        }

        foreach (Category::cases() as $category) {
            // Employees: in-app only, system only.
            $employee = match (true) {
                $channel !== Channel::InApp => $channelRefusal,
                $category !== Category::System => $categoryRefusal,
                default => null,
            };

            // Customers: never in-app; transactional and marketing only.
            $customer = match (true) {
                $channel === Channel::InApp => $channelRefusal,
                $category === Category::System => $categoryRefusal,
                default => null,
            };

            yield "employee / {$channel->value} / {$category->value}" => [RecipientType::Employee, $channel, $category, $employee];
            yield "customer / {$channel->value} / {$category->value}" => [RecipientType::Customer, $channel, $category, $customer];
        }
    }
});

it('checks the channel before the category, so the first failing rule decides (AC-114)', function () {
    expect(RecipientRules::compatibility(RecipientType::Employee, Channel::Email, Category::Marketing))
        ->toBe(NotificationRefusal::ChannelNotSupportedForRecipient)
        ->and(RecipientRules::compatibility(RecipientType::Customer, Channel::InApp, Category::System))
        ->toBe(NotificationRefusal::ChannelNotSupportedForRecipient);
});

// ---- employees (AC-51, D-40) ------------------------------------------------

it('turns the two employee facts into one answer', function (bool $live, bool $acting, ?NotificationRefusal $expected) {
    expect(RecipientRules::employee($live, $acting))->toBe($expected);
})->with([
    'live and acting' => [true, true, null],
    'live but not acting, on leave or suspended' => [true, false, NotificationRefusal::RecipientInactive],
    'not live' => [false, false, NotificationRefusal::RecipientNotFound],
    'not live, whatever the other fact says' => [false, true, NotificationRefusal::RecipientNotFound],
]);

// ---- customers (AC-51, AC-68, D-17) -----------------------------------------

it('treats a customer that does not exist as not found', function () {
    expect(RecipientRules::customer(null, Category::Transactional))->toBe(NotificationRefusal::RecipientNotFound);
});

it('checks a merge before liveness, because a merge soft-deletes the source', function () {
    $merged = notificationsContact(live: false, mergedIntoId: '01JABCDEFGHJKMNPQRSTVWXYZ1');

    expect(RecipientRules::customer($merged, Category::Transactional))->toBe(NotificationRefusal::RecipientMerged)
        ->and(RecipientRules::customer($merged, Category::Marketing))->toBe(NotificationRefusal::RecipientMerged);
});

it('treats a soft-deleted customer that was not merged as not found', function () {
    expect(RecipientRules::customer(notificationsContact(live: false), Category::Transactional))->toBe(NotificationRefusal::RecipientNotFound);
});

it('lets a live customer of any status receive a transactional message', function (string $status) {
    expect(RecipientRules::customer(notificationsContact(status: $status), Category::Transactional))->toBeNull();
})->with([['active'], ['blocked'], ['inactive']]);

it('refuses marketing to a blocked or inactive customer as recipient_not_eligible', function (string $status, ?NotificationRefusal $expected) {
    expect(RecipientRules::customer(notificationsContact(status: $status), Category::Marketing))->toBe($expected);
})->with([
    'active' => ['active', null],
    'blocked' => ['blocked', NotificationRefusal::RecipientNotEligible],
    'inactive' => ['inactive', NotificationRefusal::RecipientNotEligible],
    'a status nobody has heard of fails closed' => ['dormant', NotificationRefusal::RecipientNotEligible],
]);

// ---- the address (AC-67) ----------------------------------------------------

it('reads the e-mail address for e-mail and the phone for sms, whatsapp and push', function () {
    $contact = notificationsContact(email: 'a@example.com', phone: '+94771234567');

    expect(RecipientRules::address($contact, Channel::Email))->toBe('a@example.com')
        ->and(RecipientRules::address($contact, Channel::Sms))->toBe('+94771234567')
        ->and(RecipientRules::address($contact, Channel::Whatsapp))->toBe('+94771234567')
        ->and(RecipientRules::address($contact, Channel::Push))->toBe('+94771234567');
});

it('answers null when the address the channel needs is missing or blank', function (Channel $channel, ?string $email, ?string $phone) {
    expect(RecipientRules::address(notificationsContact(email: $email, phone: $phone), $channel))->toBeNull();
})->with([
    'email null' => [Channel::Email, null, '+94771234567'],
    'email empty' => [Channel::Email, '', '+94771234567'],
    'email blank' => [Channel::Email, '   ', '+94771234567'],
    'sms null' => [Channel::Sms, 'a@example.com', null],
    'sms empty' => [Channel::Sms, 'a@example.com', ''],
    'whatsapp blank' => [Channel::Whatsapp, 'a@example.com', "\t"],
    'push null' => [Channel::Push, 'a@example.com', null],
]);

it('does not use the other channel\'s address as a fallback', function () {
    expect(RecipientRules::address(notificationsContact(email: 'a@example.com', phone: null), Channel::Sms))->toBeNull()
        ->and(RecipientRules::address(notificationsContact(email: null, phone: '+94771234567'), Channel::Email))->toBeNull();
});

it('has no address at all for in-app, which goes to an employee id', function () {
    expect(RecipientRules::address(notificationsContact(), Channel::InApp))->toBeNull();
});

function notificationsRecipientRefusalOf(callable $call): NotificationRefused
{
    try {
        $call();
    } catch (NotificationRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The call was accepted but should have been refused.');
}
