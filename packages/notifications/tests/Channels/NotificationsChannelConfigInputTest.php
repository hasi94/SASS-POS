<?php

namespace Flexipos\Notifications\Tests\Channels;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\CredentialField;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Channels\ChannelConfigDraft;
use Flexipos\Notifications\Channels\ChannelConfigInput;
use Flexipos\Notifications\Channels\ChannelConfigPatch;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Channels\ProviderPolicy;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfig;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;

/*
|--------------------------------------------------------------------------
| Channel configuration input (T-040 plan step 5)
|--------------------------------------------------------------------------
|
| AC-3, AC-5, AC-12 to AC-16, AC-18, AC-22 parsing, AC-113 and AC-118 for
| configs. Pure datasets. The credential-field cases use a fixture driver's
| declared fields, because the shipped `log` driver has no required one.
*/

function notificationsConfigRefusalOf(callable $parse): NotificationRefused
{
    try {
        $parse();
    } catch (NotificationRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The input was accepted but should have been refused.');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function notificationsCreateBody(array $overrides = []): array
{
    return array_merge(['channel' => 'email', 'provider' => 'log'], $overrides);
}

// ---- the provider whitelist (AC-3) -----------------------------------------

it('offers exactly log and null, by data (AC-3, D-4)', function () {
    expect(ProviderPolicy::AVAILABLE)->toBe(['log', 'null'])
        ->and(ProviderPolicy::isAvailable('log'))->toBeTrue()
        ->and(ProviderPolicy::isAvailable('null'))->toBeTrue();
});

it('accepts log and null for each of the four outbound channels', function (string $channel, string $provider) {
    $draft = ChannelConfigInput::create(notificationsCreateBody(['channel' => $channel, 'provider' => $provider]));

    expect($draft->channel->value)->toBe($channel)
        ->and($draft->provider)->toBe($provider);
})->with([
    'email log' => ['email', 'log'],
    'email null' => ['email', 'null'],
    'sms log' => ['sms', 'log'],
    'sms null' => ['sms', 'null'],
    'whatsapp log' => ['whatsapp', 'log'],
    'whatsapp null' => ['whatsapp', 'null'],
    'push log' => ['push', 'log'],
    'push null' => ['push', 'null'],
]);

it('lists the four configurable channels', function () {
    expect(array_map(static fn (Channel $c): string => $c->value, ProviderPolicy::configurableChannels()))
        ->toBe(['email', 'sms', 'whatsapp', 'push']);
});

it('refuses any other provider, including a case variant, as provider_not_available', function (string $provider) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create(notificationsCreateBody(['provider' => $provider])));

    expect($refused->reason)->toBe(NotificationRefusal::ProviderNotAvailable)
        ->and($refused->field)->toBe('provider');
})->with([
    'ses' => ['ses'],
    'smtp' => ['smtp'],
    'empty' => [''],
    'upper case LOG' => ['LOG'],
    'capitalised Null' => ['Null'],
    'trailing space' => ['log '],
]);

it('refuses a provider that is not a string as a validation error, not a provider', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create(notificationsCreateBody(['provider' => 1])));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('provider');
});

// ---- the channel (AC-5, AC-13, AC-113) -------------------------------------

it('refuses webhook as channel_not_supported (AC-5)', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create(notificationsCreateBody(['channel' => 'webhook'])));

    expect($refused->reason)->toBe(NotificationRefusal::ChannelNotSupported)
        ->and($refused->field)->toBe('channel');
});

it('refuses in_app as channel_not_configurable (AC-113)', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create(notificationsCreateBody(['channel' => 'in_app'])));

    expect($refused->reason)->toBe(NotificationRefusal::ChannelNotConfigurable)
        ->and($refused->field)->toBe('channel');
});

it('refuses a channel that is not exactly a documented value and never coerces it (AC-13)', function (mixed $channel) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create(notificationsCreateBody(['channel' => $channel])));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('channel');
})->with([
    'capitalised' => ['Email'],
    'leading space' => [' email'],
    'an integer' => [1],
    'unknown' => ['fax'],
    'null' => [null],
]);

it('requires a channel and a provider', function (string $missing) {
    $body = notificationsCreateBody();
    unset($body[$missing]);

    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create($body));

    expect($refused->field)->toBe($missing);
})->with(['channel', 'provider']);

// ---- is_active on create (AC-12, AC-118) -----------------------------------

it('defaults a new config to inactive and accepts a JSON boolean (D-9)', function () {
    expect(ChannelConfigInput::create(notificationsCreateBody())->isActive)->toBeFalse()
        ->and(ChannelConfigInput::create(notificationsCreateBody(['is_active' => true]))->isActive)->toBeTrue()
        ->and(ChannelConfigInput::create(notificationsCreateBody(['is_active' => false]))->isActive)->toBeFalse();
});

it('refuses is_active that is not a JSON boolean', function (mixed $value) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create(notificationsCreateBody(['is_active' => $value])));

    expect($refused->field)->toBe('is_active');
})->with([['true'], [1], [0], [null]]);

it('refuses an unknown key on create, naming every one', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::create(notificationsCreateBody(['sent_today' => 5, 'mystery' => 1])));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->context)->toBe(['fields' => ['sent_today', 'mystery']]);
});

// ---- from_address (AC-14) ---------------------------------------------------

it('accepts a plain e-mail from address, and null', function (?string $address) {
    expect(ChannelConfigInput::fromAddress($address, Channel::Email))->toBe($address);
})->with([
    'plain' => ['shop@example.com'],
    'plus and dots' => ['a.b+c@sub.example.co'],
    'null' => [null],
]);

it('refuses an e-mail from address that is not one bare, plain address', function (mixed $address) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::fromAddress($address, Channel::Email));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('from_address');
})->with([
    'a display name' => ['Shop <shop@example.com>'],
    'two addresses' => ['a@example.com, b@example.com'],
    'a comma alone' => ['a,b@example.com'],
    'a header injection' => ["a@example.com\r\nBcc: x@y.com"],
    'a trailing newline' => ["a@example.com\n"],
    'a bell' => ["a@example.com\x07"],
    'a leading space, never trimmed' => [' a@example.com'],
    'a trailing space, never trimmed' => ['a@example.com '],
    'a quoted local part' => ['"a b"@example.com'],
    'no at sign' => ['example.com'],
    'an integer' => [5],
    'empty' => [''],
]);

it('allows an e-mail from address of exactly 191 characters and refuses 192', function () {
    $at191 = 'a@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 57).'.com';
    $at192 = 'a@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.com';

    expect(strlen($at191))->toBe(191)
        ->and(strlen($at192))->toBe(192)
        ->and(ChannelConfigInput::fromAddress($at191, Channel::Email))->toBe($at191)
        ->and(fn () => ChannelConfigInput::fromAddress($at192, Channel::Email))->toThrow(NotificationRefused::class);
});

it('accepts a 1 to 50 character sender for the other outbound channels, untrimmed', function (Channel $channel) {
    expect(ChannelConfigInput::fromAddress('Flexi Shop', $channel))->toBe('Flexi Shop')
        ->and(ChannelConfigInput::fromAddress(' Shop ', $channel))->toBe(' Shop ')
        ->and(ChannelConfigInput::fromAddress(str_repeat('x', 50), $channel))->toBe(str_repeat('x', 50))
        ->and(ChannelConfigInput::fromAddress(null, $channel))->toBeNull();
})->with([
    'sms' => [Channel::Sms],
    'whatsapp' => [Channel::Whatsapp],
    'push' => [Channel::Push],
]);

it('refuses a sender that is empty, over 50, or holds a control character', function (string $address) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::fromAddress($address, Channel::Sms));

    expect($refused->field)->toBe('from_address');
})->with([
    'empty' => [''],
    'fifty-one' => [str_repeat('x', 51)],
    'a bell' => ["Shop\x07"],
    'a newline' => ["Shop\nTwo"],
]);

// ---- daily_limit (AC-15) ----------------------------------------------------

it('accepts a null or whole daily limit from 1 to 1,000,000', function (?int $limit) {
    expect(ChannelConfigInput::dailyLimit($limit))->toBe($limit);
})->with([[null], [1], [1000000]]);

it('refuses a daily limit that is zero, negative, fractional, a string or too large', function (mixed $limit) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::dailyLimit($limit));

    expect($refused->field)->toBe('daily_limit');
})->with([[0], [-1], [1.5], ['5'], [1000001], [true]]);

// ---- settings (AC-16) -------------------------------------------------------

it('accepts a small object of strings, booleans and integers', function () {
    $settings = ['region' => 'eu', 'retries' => 3, 'sandbox' => true, 'label' => str_repeat('x', 200)];

    expect(ChannelConfigInput::settings($settings))->toBe($settings)
        ->and(ChannelConfigInput::settings([]))->toBe([]);
});

it('refuses settings with too many keys, a long value, a nested value or too large a serialisation', function (mixed $settings) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::settings($settings));

    expect($refused->reason)->toBe(NotificationRefusal::SettingsInvalid)
        ->and($refused->field)->toBe('settings');
})->with([
    'twenty-one keys' => [array_combine(array_map(fn ($i) => 'k'.$i, range(1, 21)), array_fill(0, 21, 'v'))],
    'a 201 character value' => [['region' => str_repeat('x', 201)]],
    'a nested object' => [['region' => ['a' => 1]]],
    'a nested list' => [['region' => [1, 2]]],
    'a float' => [['ratio' => 1.5]],
    'null' => [['region' => null]],
    'a list instead of an object' => [['eu', 'us']],
    'a string instead of an object' => ['region=eu'],
    'a 4,001 character serialisation' => [array_combine(array_map(fn ($i) => 'k'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(1, 20)), array_fill(0, 20, str_repeat('x', 200)))],
    'invalid UTF-8' => [['region' => "e\xC3\x28"]],
]);

it('refuses a settings key that names a secret, in any case, as secret_in_settings', function (string $key) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::settings([$key => 'x']));

    expect($refused->reason)->toBe(NotificationRefusal::SecretInSettings)
        ->and($refused->field)->toBe('settings')
        ->and($refused->context)->toBe(['keys' => [$key]]);
})->with([
    'ApiKey' => ['ApiKey'],
    'password_x' => ['password_x'],
    'myToken' => ['myToken'],
    'credential' => ['credential'],
    'monkey' => ['monkey'],
    'a secret' => ['client_secret'],
    'pass' => ['smtp_pass'],
    'pwd' => ['DB_PWD'],
    'auth' => ['oauth_url'],
    'bearer' => ['Bearer'],
    'sid' => ['account_sid'],
    'api' => ['apiUser'],
]);

it('still lets the settings keys the spec and the fixtures use through the widened word list (S-4)', function () {
    expect(ChannelConfigInput::settings(['region' => 'eu', 'retries' => 3, 'dry_run' => true, 'reply_to' => 'a', 'timeout_seconds' => 5, 'sender_name' => 'x']))->toHaveCount(6);
});

it('lets an ordinary settings key through', function () {
    expect(ChannelConfigInput::settings(['region' => 'eu']))->toBe(['region' => 'eu']);
});

// ---- credentials (AC-18) ----------------------------------------------------

/**
 * @return list<CredentialField>
 */
function notificationsLogFields(): array
{
    return [new CredentialField('sandbox_token', false)];
}

/**
 * @return list<CredentialField>
 */
function notificationsFixtureFields(): array
{
    return [new CredentialField('api_user', true), new CredentialField('api_note', false)];
}

it('accepts the declared credential field of the log driver', function () {
    expect(ChannelConfigInput::credentials(['sandbox_token' => 'FAKE'], notificationsLogFields()))->toBe(['sandbox_token' => 'FAKE']);
});

it('refuses an undeclared credential key, reporting the count and the declared names only (W-7)', function () {
    $sentinel = 'SANDBOX-T040-PASTED-AS-A-KEY-NOT-A-SECRET';
    $refused = notificationsConfigRefusalOf(
        fn () => ChannelConfigInput::credentials(['sandbox_token' => 'FAKE', $sentinel => '1', 'y' => '2'], notificationsLogFields()),
    );

    expect($refused->reason)->toBe(NotificationRefusal::CredentialFieldUnknown)
        ->and($refused->field)->toBe('credentials')
        ->and($refused->context)->toBe(['count' => 2, 'declared' => ['sandbox_token']])
        ->and($refused->getMessage())->toContain('2 credential field(s)')->toContain('sandbox_token')
        ->and($refused->getMessage())->not->toContain($sentinel)
        ->and(json_encode($refused->context))->not->toContain($sentinel);
});

it('refuses a missing required credential field, naming it', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::credentials(['api_note' => 'n'], notificationsFixtureFields()));

    expect($refused->reason)->toBe(NotificationRefusal::CredentialFieldMissing)
        ->and($refused->context)->toBe(['fields' => ['api_user']]);
});

it('accepts a body that omits an optional field', function () {
    expect(ChannelConfigInput::credentials(['api_user' => 'u'], notificationsFixtureFields()))->toBe(['api_user' => 'u']);
});

it('refuses any credentials for a driver that declares none, as credentials_not_supported', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::credentials(['sandbox_token' => 'x'], []));

    expect($refused->reason)->toBe(NotificationRefusal::CredentialsNotSupported)
        ->and($refused->field)->toBe('credentials');
});

it('refuses credentials that are empty, a list, a non-string value or an over-long value', function (mixed $credentials) {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::credentials($credentials, notificationsLogFields()));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('credentials');
})->with([
    'an empty object' => [[]],
    'a list' => [['a']],
    'a number' => [['sandbox_token' => 5]],
    'null inside' => [['sandbox_token' => null]],
    'a string body' => ['sandbox_token'],
    'a 2,001 character value' => [['sandbox_token' => str_repeat('x', 2001)]],
]);

// ---- update (AC-22, AC-118) -------------------------------------------------

it('parses an update into only the fields it names', function () {
    $patch = ChannelConfigInput::update(['daily_limit' => 10, 'from_address' => 'a@example.com'], Channel::Email);

    expect($patch->changes)->toEqual(['daily_limit' => 10, 'from_address' => 'a@example.com'])
        ->and($patch->credentialsGiven)->toBeFalse()
        ->and($patch->credentials)->toBeNull();
});

it('lets an update clear a nullable field with an explicit null', function () {
    $patch = ChannelConfigInput::update(['daily_limit' => null, 'settings' => null], Channel::Sms);

    expect($patch->changes)->toEqual(['daily_limit' => null, 'settings' => null]);
});

it('tells an omitted credentials key from an explicit null that clears them', function () {
    $clear = ChannelConfigInput::update(['credentials' => null], Channel::Email);
    $replace = ChannelConfigInput::update(['credentials' => ['sandbox_token' => 'x']], Channel::Email);

    expect($clear->credentialsGiven)->toBeTrue()
        ->and($clear->credentials)->toBeNull()
        ->and($replace->credentialsGiven)->toBeTrue()
        ->and($replace->credentials)->toBe(['sandbox_token' => 'x']);
});

it('refuses an empty update body', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::update([], Channel::Email));

    expect($refused->reason)->toBe(NotificationRefusal::Validation);
});

it('names every forbidden key of an update together', function () {
    $body = [
        'id' => 'x', 'channel' => 'sms', 'provider' => 'log', 'sent_today' => 1, 'sent_today_date' => '2026-01-01',
        'credentials_updated_at' => 'x', 'created_at' => 'x', 'updated_at' => 'x', 'mystery' => 1,
    ];

    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::update($body, Channel::Email));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->context)->toBe(['fields' => array_keys($body)]);
});

it('refuses is_active in an update as not_updatable_here (AC-118)', function () {
    $refused = notificationsConfigRefusalOf(fn () => ChannelConfigInput::update(['is_active' => true], Channel::Email));

    expect($refused->reason)->toBe(NotificationRefusal::NotUpdatableHere)
        ->and($refused->context)->toBe(['fields' => ['is_active']]);
});

it('validates an update field against the channel the config already has', function () {
    expect(fn () => ChannelConfigInput::update(['from_address' => 'Flexi Shop'], Channel::Email))->toThrow(NotificationRefused::class)
        ->and(ChannelConfigInput::update(['from_address' => 'Flexi Shop'], Channel::Sms)->changes)->toBe(['from_address' => 'Flexi Shop']);
});

// ---- create carries credentials through unparsed, for the driver's fields --

it('hands a create body credentials back raw, to be checked against the driver fields', function () {
    $draft = ChannelConfigInput::create(notificationsCreateBody(['credentials' => ['sandbox_token' => 'x']]));
    $none = ChannelConfigInput::create(notificationsCreateBody());

    expect($draft->hasCredentials)->toBeTrue()
        ->and($draft->credentials)->toBe(['sandbox_token' => 'x'])
        ->and($none->hasCredentials)->toBeFalse();
});

// ---- plaintext credentials stay out of stack traces (review S-1) -------------

it('marks every parameter that can hold a plaintext credential as sensitive', function (string $class, string $method, string $parameter) {
    $found = null;

    foreach ((new ReflectionMethod($class, $method))->getParameters() as $candidate) {
        if ($candidate->getName() === $parameter) {
            $found = $candidate;
        }
    }

    expect($found)->not->toBeNull()
        ->and($found?->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'the vault seal' => [CredentialVault::class, 'seal', 'credentials'],
    'the credentials check' => [ChannelConfigInput::class, 'credentials', 'value'],
    'the create body' => [ChannelConfigInput::class, 'create', 'body'],
    'the update body' => [ChannelConfigInput::class, 'update', 'body'],
    'the create draft' => [ChannelConfigDraft::class, '__construct', 'credentials'],
    'the update patch' => [ChannelConfigPatch::class, '__construct', 'credentials'],
    'the create command' => [CreateChannelConfig::class, '__construct', 'fields'],
    'the update command' => [UpdateChannelConfig::class, '__construct', 'fields'],
]);
