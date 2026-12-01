<?php

namespace Flexipos\Notifications\Tests\Consent;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\RecipientType;
use Flexipos\Notifications\Consent\ConsentPolicy;
use Flexipos\Notifications\Consent\ConsentStatus;

/*
|--------------------------------------------------------------------------
| The consent rule (T-040 plan step 8; AC-62 to AC-66, D-16)
|--------------------------------------------------------------------------
|
| Pure. Marketing fails closed; transactional is sent unless opted out;
| an employee is never consulted. The rule answers with the refusal code a
| suppressed delivery stores, or null when the send is allowed.
*/

it('decides every combination of recipient, category and recorded consent', function (RecipientType $type, Category $category, ?ConsentStatus $consent, ?NotificationRefusal $expected) {
    expect(ConsentPolicy::decide($type, $category, $consent))->toBe($expected);
})->with([
    // Customers, marketing: an opt-in is required (AC-62).
    'customer marketing, no row' => [RecipientType::Customer, Category::Marketing, null, NotificationRefusal::ConsentMissing],
    'customer marketing, opted in' => [RecipientType::Customer, Category::Marketing, ConsentStatus::OptedIn, null],
    'customer marketing, opted out' => [RecipientType::Customer, Category::Marketing, ConsentStatus::OptedOut, NotificationRefusal::ConsentOptedOut],
    // Customers, transactional: allowed unless opted out (AC-63).
    'customer transactional, no row' => [RecipientType::Customer, Category::Transactional, null, null],
    'customer transactional, opted in' => [RecipientType::Customer, Category::Transactional, ConsentStatus::OptedIn, null],
    'customer transactional, opted out' => [RecipientType::Customer, Category::Transactional, ConsentStatus::OptedOut, NotificationRefusal::ConsentOptedOut],
    // Employees: never consulted (AC-64).
    'employee system, no row' => [RecipientType::Employee, Category::System, null, null],
    'employee system, opted in' => [RecipientType::Employee, Category::System, ConsentStatus::OptedIn, null],
    'employee system, opted out' => [RecipientType::Employee, Category::System, ConsentStatus::OptedOut, null],
]);

it('keeps a consent decision independent of the customer status, because eligibility is decided earlier', function () {
    // A blocked or inactive customer never reaches here for marketing (AC-68 refuses it as
    // recipient_not_eligible first); for transactional the status plays no part.
    expect(ConsentPolicy::decide(RecipientType::Customer, Category::Transactional, null))->toBeNull();
});

it('fails closed for an unexpected pairing: a customer in the system category is not allowed through', function () {
    expect(ConsentPolicy::decide(RecipientType::Customer, Category::System, null))->toBe(NotificationRefusal::ConsentMissing);
});

it('never consults the row for an employee, whatever the category', function (Category $category) {
    expect(ConsentPolicy::consults(RecipientType::Employee, $category))->toBeFalse();
})->with([[Category::System], [Category::Transactional], [Category::Marketing]]);

it('consults the row for every customer category', function (Category $category) {
    expect(ConsentPolicy::consults(RecipientType::Customer, $category))->toBeTrue();
})->with([[Category::Transactional], [Category::Marketing], [Category::System]]);

it('names the two consent statuses, and the channels and categories a consent may be recorded for', function () {
    expect(array_map(static fn (ConsentStatus $s): string => $s->value, ConsentStatus::cases()))->toBe(['opted_in', 'opted_out'])
        ->and(array_map(static fn ($c): string => $c->value, ConsentPolicy::consentChannels()))->toBe(['email', 'sms', 'whatsapp', 'push'])
        ->and(array_map(static fn ($c): string => $c->value, ConsentPolicy::consentCategories()))->toBe(['transactional', 'marketing']);
});

it('says the reason a suppressed delivery stores is the refusal code itself', function () {
    expect(NotificationRefusal::ConsentMissing->value)->toBe('consent_missing')
        ->and(NotificationRefusal::ConsentOptedOut->value)->toBe('consent_opted_out');
});
