<?php

declare(strict_types=1);

namespace Flexipos\Customers\Tests\Customers;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Customers\CustomerContact;
use Flexipos\Contracts\Customers\CustomerContacts;
use Flexipos\Customers\Customers\ContractCustomerContacts;
use Flexipos\Customers\Tests\Support\CustomersSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 13 - the published CustomerContacts contract (AC-115)
|--------------------------------------------------------------------------
|
| The notifications package never reads a customers table; this adapter is
| the one answer. A merged or soft-deleted customer is still answered, with
| `live` false, and an unknown id is answered with nothing.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/customers-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    customersEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function contactsContract(): CustomerContacts
{
    /** @var CustomerContacts $contacts */
    $contacts = app(CustomerContacts::class);

    return $contacts;
}

function contactsUlid(): string
{
    return strtoupper((string) Str::ulid());
}

/**
 * A customer under an id the test chose (the seed returns the id it generated, not an override).
 *
 * @param  array<string, mixed>  $overrides
 */
function contactsCustomer(string $name, array $overrides = []): string
{
    $id = contactsUlid();

    CustomersSeed::customer($name, array_merge(['id' => $id], $overrides));

    return $id;
}

it('resolves the contract to the customers implementation, as a singleton (AC-115)', function () {
    expect(app(CustomerContacts::class))->toBeInstanceOf(ContractCustomerContacts::class)
        ->and(app(CustomerContacts::class))->toBe(app(CustomerContacts::class));
});

it('answers a live customer with its address data exactly as stored (AC-115)', function () {
    $id = contactsCustomer('Jane', ['email' => 'jane@example.com', 'phone' => '+94771234567']);

    $contact = contactsContract()->contactOf($id);

    expect($contact)->toBeInstanceOf(CustomerContact::class)
        ->and($contact?->id)->toBe($id)
        ->and($contact?->live)->toBeTrue()
        ->and($contact?->mergedIntoId)->toBeNull()
        ->and($contact?->status)->toBe('active')
        ->and($contact?->email)->toBe('jane@example.com')
        ->and($contact?->phone)->toBe('+94771234567');
});

it('keeps an absent address absent rather than turning it into an empty string (AC-67)', function () {
    $id = contactsCustomer('No contact');

    $contact = contactsContract()->contactOf($id);

    expect($contact?->email)->toBeNull()
        ->and($contact?->phone)->toBeNull();

    $blank = contactsCustomer('Blank', ['email' => '', 'phone' => '']);

    expect(contactsContract()->contactOf($blank)?->email)->toBe('');
});

it('still answers a merged-away customer, not live, naming the survivor (AC-115)', function () {
    $survivor = contactsCustomer('Survivor');
    $source = contactsCustomer('Source', ['deleted_at' => CustomersSeed::NOW, 'merged_into_id' => $survivor, 'email' => 'old@example.com']);

    $contact = contactsContract()->contactOf($source);

    expect($contact?->live)->toBeFalse()
        ->and($contact?->mergedIntoId)->toBe($survivor)
        ->and($contact?->email)->toBe('old@example.com');
});

it('still answers a soft-deleted customer that was not merged, not live (AC-115)', function () {
    $id = contactsCustomer('Gone', ['deleted_at' => CustomersSeed::NOW]);

    $contact = contactsContract()->contactOf($id);

    expect($contact)->not->toBeNull()
        ->and($contact?->live)->toBeFalse()
        ->and($contact?->mergedIntoId)->toBeNull();
});

it('carries the status as the customers package words it, blocked and inactive included (AC-68)', function (string $status) {
    $id = contactsCustomer('Someone', ['status' => $status]);

    expect(contactsContract()->contactOf($id)?->status)->toBe($status);
})->with(['active', 'blocked', 'inactive']);

it('answers nothing for an unknown id and for text that is not an id (AC-115)', function (string $id) {
    contactsCustomer('Someone');

    expect(contactsContract()->contactOf($id))->toBeNull();
})->with([
    'a well-formed id nobody holds' => ['01HZZZZZZZZZZZZZZZZZZZZZZZ'],
    'an empty string' => [''],
    'text' => ['not-an-id'],
    'a wildcard' => ['%'],
    'too long' => ['01HZZZZZZZZZZZZZZZZZZZZZZZZ'],
]);

it('folds a lower-case id to the stored upper case', function () {
    $id = contactsCustomer('Jane');

    expect(contactsContract()->contactOf(strtolower($id))?->id)->toBe($id);
});

it('reads only the customers table and changes nothing (AC-115)', function () {
    $id = contactsCustomer('Jane', ['email' => 'jane@example.com']);

    $statements = [];
    CustomersSeed::connection()->listen(static function ($query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    contactsContract()->contactOf($id);

    expect($statements)->toHaveCount(1)
        ->and($statements[0])->toStartWith('select')
        ->and($statements[0])->toContain('"customers"')
        ->and($statements[0])->not->toContain('credit_balance')
        ->and($statements[0])->not->toContain('loyalty_points');
});
