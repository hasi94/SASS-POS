<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Consent;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Consent\ConsentInput;
use Flexipos\Notifications\Consent\ConsentStatus;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;

/*
|--------------------------------------------------------------------------
| T-040 plan step 13 - parsing a consent record (AC-61), pure
|--------------------------------------------------------------------------
*/

/**
 * @return array<string, mixed>
 */
function validConsent(): array
{
    return ['channel' => 'email', 'category' => 'marketing', 'status' => 'opted_in', 'source' => 'staff'];
}

it('parses a valid body, with the note optional and kept exactly as given (AC-61)', function () {
    $draft = ConsentInput::parse(validConsent());

    expect($draft->channel)->toBe(Channel::Email)
        ->and($draft->category)->toBe(Category::Marketing)
        ->and($draft->status)->toBe(ConsentStatus::OptedIn)
        ->and($draft->source)->toBe('staff')
        ->and($draft->note)->toBeNull();

    $withNote = ConsentInput::parse(array_merge(validConsent(), ['note' => '  asked at the till  ']));

    expect($withNote->note)->toBe('  asked at the till  ');
});

it('accepts every channel that leaves the system and both categories (AC-61)', function (string $channel, string $category) {
    $draft = ConsentInput::parse(array_merge(validConsent(), ['channel' => $channel, 'category' => $category]));

    expect($draft->channel->value)->toBe($channel)
        ->and($draft->category->value)->toBe($category);
})->with([
    ['email', 'transactional'], ['email', 'marketing'],
    ['sms', 'transactional'], ['sms', 'marketing'],
    ['whatsapp', 'transactional'], ['whatsapp', 'marketing'],
    ['push', 'transactional'], ['push', 'marketing'],
]);

it('accepts both statuses (AC-61)', function (string $status) {
    expect(ConsentInput::parse(array_merge(validConsent(), ['status' => $status]))->status->value)->toBe($status);
})->with(['opted_in', 'opted_out']);

it('refuses what a consent can never be recorded for, naming the field (AC-61)', function (array $override, string $field) {
    $refused = NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => ConsentInput::parse(array_merge(validConsent(), $override)));

    expect($refused->field)->toBe($field);
})->with([
    'in_app has no consent' => [['channel' => 'in_app'], 'channel'],
    'webhook has no consent' => [['channel' => 'webhook'], 'channel'],
    'a channel in the wrong case' => [['channel' => 'Email'], 'channel'],
    'a list of channels' => [['channel' => ['email']], 'channel'],
    'system is never offered to a customer' => [['category' => 'system'], 'category'],
    'an unknown category' => [['category' => 'promo'], 'category'],
    'a status in the wrong case' => [['status' => 'Opted_In'], 'status'],
    'a boolean status' => [['status' => true], 'status'],
    'an empty source' => [['source' => ''], 'source'],
    'a source of 51 characters' => [['source' => str_repeat('s', 51)], 'source'],
    'a source that is not text' => [['source' => 5], 'source'],
    'a note of 256 characters' => [['note' => str_repeat('n', 256)], 'note'],
    'a note with a control character' => [['note' => "a\nb"], 'note'],
    'an empty note' => [['note' => ''], 'note'],
]);

it('takes a source of exactly 50 characters and a note of exactly 255, counted as characters (AC-61)', function () {
    $draft = ConsentInput::parse(array_merge(validConsent(), ['source' => str_repeat('é', 50), 'note' => str_repeat('日', 255)]));

    expect(mb_strlen($draft->source))->toBe(50)
        ->and(mb_strlen((string) $draft->note))->toBe(255);
});

it('refuses a missing required field, naming it (AC-61)', function (string $missing) {
    $body = validConsent();
    unset($body[$missing]);

    $refused = NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => ConsentInput::parse($body));

    expect($refused->field)->toBe($missing);
})->with(['channel', 'category', 'status', 'source']);

it('refuses every key it does not know, all named together, including the ones the actor and the customer own (AC-61)', function () {
    $refused = NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => ConsentInput::parse(array_merge(validConsent(), [
        'recorded_by' => 'x', 'customer_id' => 'y', 'id' => 'z',
    ])));

    expect($refused->context['fields'])->toBe(['recorded_by', 'customer_id', 'id']);
});
