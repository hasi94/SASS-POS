<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Channels;

use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 10 - the credential vault (AC-10, AC-19, AC-21, AC-112)
|--------------------------------------------------------------------------
|
| The key is generated inside each test and put into the configuration, the
| way `PluginSettingsStoreTest` does it. Nothing here reads `.env`, and the
| sentinel is a clearly fake value that is not a secret.
*/

uses(TestCase::class);

const NOTIFICATIONS_SENTINEL = 'SANDBOX-T040-NOT-A-SECRET-7f3a91c2';

function notificationsGenerateKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

/**
 * @param  list<string>  $previous
 */
function notificationsUseKey(?string $key, array $previous = []): void
{
    config(['app.key' => $key, 'app.previous_keys' => $previous]);
    app()->forgetInstance('encrypter');
    app()->forgetInstance(CredentialVault::class);
}

function notificationsVault(): CredentialVault
{
    /** @var CredentialVault $vault */
    $vault = app(CredentialVault::class);

    return $vault;
}

beforeEach(function () {
    notificationsUseKey(notificationsGenerateKey());
});

afterEach(function () {
    app()->forgetInstance('encrypter');
});

it('stores the sentinel as ciphertext only, and opens it back (AC-19)', function () {
    $sealed = notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    expect($sealed)->not->toContain(NOTIFICATIONS_SENTINEL)
        ->and($sealed)->not->toContain('sandbox_token')
        ->and(base64_decode($sealed, true) ?: '')->not->toContain(NOTIFICATIONS_SENTINEL);

    $opened = notificationsVault()->open($sealed);

    expect($opened)->toBeInstanceOf(DriverCredentials::class)
        ->and($opened->names())->toBe(['sandbox_token'])
        ->and($opened->get('sandbox_token'))->toBe(NOTIFICATIONS_SENTINEL);
});

it('seals the same credentials to a different string each time (a fresh IV)', function () {
    $first = notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]);
    $second = notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    expect($first)->not->toBe($second);
});

it('fails loudly with credentials_undecryptable under a different key, naming no value (AC-21)', function () {
    $sealed = notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    notificationsUseKey(notificationsGenerateKey());

    $refused = NotificationsRefusals::expect(NotificationRefusal::CredentialsUndecryptable, fn () => notificationsVault()->open($sealed));

    expect($refused->getMessage())->not->toContain(NOTIFICATIONS_SENTINEL)
        ->and($refused->getMessage())->not->toContain($sealed)
        ->and(json_encode($refused->context))->not->toContain($sealed);
});

it('still opens a credential sealed under a key now listed as a previous key (AC-21)', function () {
    $first = notificationsGenerateKey();
    notificationsUseKey($first);
    $sealed = notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    notificationsUseKey(notificationsGenerateKey(), [$first]);

    expect(notificationsVault()->open($sealed)->get('sandbox_token'))->toBe(NOTIFICATIONS_SENTINEL);
});

it('is undecryptable when no key is configured at all (AC-21)', function (?string $key) {
    $sealed = notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    notificationsUseKey($key);

    NotificationsRefusals::expect(NotificationRefusal::CredentialsUndecryptable, fn () => notificationsVault()->open($sealed));
})->with([
    'null' => [null],
    'empty' => [''],
]);

it('is undecryptable for truncated, corrupted and foreign text (AC-21)', function (string $mutation) {
    $sealed = notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    $bad = match ($mutation) {
        'truncated' => substr($sealed, 0, (int) (strlen($sealed) / 2)),
        'one byte changed' => substr($sealed, 0, 40).(substr($sealed, 40, 1) === 'A' ? 'B' : 'A').substr($sealed, 41),
        'empty' => '',
        'plain text' => 'not ciphertext at all',
        'the sentinel itself' => NOTIFICATIONS_SENTINEL,
        default => throw new \InvalidArgumentException($mutation),
    };

    NotificationsRefusals::expect(NotificationRefusal::CredentialsUndecryptable, fn () => notificationsVault()->open($bad), $mutation);
})->with(['truncated', 'one byte changed', 'empty', 'plain text', 'the sentinel itself']);

it('is undecryptable when the decrypted text is not an object of strings, and passes nothing partial on (AC-21)', function (string $plaintext) {
    $sealed = app('encrypter')->encryptString($plaintext);

    NotificationsRefusals::expect(NotificationRefusal::CredentialsUndecryptable, fn () => notificationsVault()->open($sealed), $plaintext);
})->with([
    'not json' => ['{not json'],
    'a list' => ['["a","b"]'],
    'a scalar' => ['"just a string"'],
    'a number value' => ['{"sandbox_token":5}'],
    'a nested value' => ['{"sandbox_token":{"x":"y"}}'],
    'null' => ['null'],
]);

it('refuses to seal with no key configured, writing nothing (AC-112)', function (?string $key) {
    notificationsUseKey($key);

    $refused = NotificationsRefusals::expect(NotificationRefusal::EncryptionUnavailable, fn () => notificationsVault()->seal(['sandbox_token' => NOTIFICATIONS_SENTINEL]));

    expect($refused->getMessage())->not->toContain(NOTIFICATIONS_SENTINEL);
})->with([
    'null' => [null],
    'empty' => [''],
    'a key of the wrong length' => ['base64:'.'QUJD'],
]);

it('reports whether a key is configured, without sealing anything', function () {
    expect(notificationsVault()->isAvailable())->toBeTrue();

    notificationsUseKey(null);

    expect(notificationsVault()->isAvailable())->toBeFalse();
});

it('replaces every stored value with [redacted] in a message (AC-10)', function () {
    $credentials = new DriverCredentials(['api_key' => 'alpha-secret-1', 'api_secret' => 'beta-secret-2']);

    $redacted = notificationsVault()->redact('failed with alpha-secret-1 and beta-secret-2, again alpha-secret-1', $credentials);

    expect($redacted)->toBe('failed with [redacted] and [redacted], again [redacted]');
});

it('redacts the longer value first, so a value that contains another leaves no fragment (AC-10)', function () {
    $credentials = new DriverCredentials(['short' => 'abc', 'long' => 'abcdef-tail']);

    $redacted = notificationsVault()->redact('token abcdef-tail rejected', $credentials);

    expect($redacted)->toBe('token [redacted] rejected')
        ->and($redacted)->not->toContain('tail');
});

it('truncates a redacted message to 500 characters, counted as characters (AC-10)', function () {
    $credentials = new DriverCredentials(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    $long = NOTIFICATIONS_SENTINEL.str_repeat('é', 600);
    $redacted = notificationsVault()->redact($long, $credentials);

    expect(mb_strlen($redacted))->toBe(500)
        ->and($redacted)->toStartWith('[redacted]é')
        ->and($redacted)->not->toContain(NOTIFICATIONS_SENTINEL);

    expect(mb_strlen(notificationsVault()->redact(str_repeat('x', 500), $credentials)))->toBe(500)
        ->and(mb_strlen(notificationsVault()->redact(str_repeat('x', 501), $credentials)))->toBe(500);
});

it('redacts before it truncates, so a value cut by the limit still never appears (AC-10)', function () {
    $credentials = new DriverCredentials(['sandbox_token' => NOTIFICATIONS_SENTINEL]);

    // The value starts at character 495: truncating first would leave its first five characters.
    $message = str_repeat('x', 495).NOTIFICATIONS_SENTINEL;
    $redacted = notificationsVault()->redact($message, $credentials);

    expect($redacted)->not->toContain('SANDB')
        ->and(mb_strlen($redacted))->toBe(500);
});

it('leaves a message alone when it holds no stored value, and ignores an empty stored value', function () {
    $credentials = new DriverCredentials(['sandbox_token' => '']);

    expect(notificationsVault()->redact('plain failure', $credentials))->toBe('plain failure')
        ->and(notificationsVault()->redact('', $credentials))->toBe('')
        ->and(notificationsVault()->redact('x', new DriverCredentials([])))->toBe('x');
});

it('keeps a multi-byte message valid UTF-8 through truncation', function () {
    $credentials = new DriverCredentials([]);

    expect(preg_match('//u', notificationsVault()->redact(str_repeat('日本語', 300), $credentials)))->toBe(1);
});
