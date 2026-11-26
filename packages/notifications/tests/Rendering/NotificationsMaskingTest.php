<?php

namespace Flexipos\Notifications\Tests\Rendering;

use Flexipos\Notifications\Rendering\Masking;

/*
|--------------------------------------------------------------------------
| Address masking (T-040 plan step 7; AC-8, AC-92)
|--------------------------------------------------------------------------
|
| Pure. A masked address is what a log line or a read without content
| permission may show: never the whole address.
*/

it('masks an e-mail as its first character, three stars and the domain', function (string $address, string $masked) {
    expect(Masking::address($address))->toBe($masked);
})->with([
    'plain' => ['alice@example.com', 'a***@example.com'],
    'a single-character local part' => ['a@example.com', 'a***@example.com'],
    'a multi-byte first character' => ['élise@example.com', 'é***@example.com'],
    'a plus tag' => ['bob+tag@example.co.uk', 'b***@example.co.uk'],
    'no local part' => ['@example.com', '***@example.com'],
]);

it('masks a phone number as three stars and its last two digits', function (string $phone, string $masked) {
    expect(Masking::address($phone))->toBe($masked);
})->with([
    'international' => ['+94771234567', '***67'],
    'with spaces and dashes' => ['+94 77-123 4567', '***67'],
    'local format' => ['0771234567', '***67'],
    'two digits' => ['12', '***12'],
]);

it('leaves null as null, so a missing address stays missing', function () {
    expect(Masking::address(null))->toBeNull();
});

it('gives only stars when there is nothing to show', function (string $value) {
    expect(Masking::address($value))->toBe('***');
})->with([
    'empty' => [''],
    'a single digit' => ['7'],
    'letters only' => ['abcdef'],
]);

it('never carries the original local part or the middle digits into the mask', function () {
    expect(Masking::address('alice@example.com'))->not->toContain('lice')
        ->and(Masking::address('+94771234567'))->not->toContain('771234');
});

it('masks by the last at sign, so a quoted at sign cannot move the domain', function () {
    expect(Masking::address('a@b@example.com'))->toBe('a***@example.com');
});
