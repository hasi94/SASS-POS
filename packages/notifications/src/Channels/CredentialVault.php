<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Channels;

use SensitiveParameter;

use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Support\Limits;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Throwable;

/**
 * The one class that touches the application's encrypter (T-040 plan
 * Ruling 4, AC-10, AC-19, AC-21, AC-112, D-46).
 *
 * **Laravel's encrypter keyed by `APP_KEY`** (authenticated AES, previous
 * keys honoured through `APP_PREVIOUS_KEYS`), exactly as `plugin_settings`
 * does it. No new secret is needed. The choice of key is confined to this
 * file: moving provider credentials to a key of their own (owner question
 * 10, `docs/database.md` section 4.4) is a one-class change.
 *
 * **The encrypter is resolved on every call, never held.** Tests swap the
 * key between a seal and an open to prove the failure path, and a long-lived
 * worker must see a rotated key without a restart.
 *
 * Nothing here ever puts a plaintext value, or the ciphertext, into an
 * exception message or a refusal context: a refusal names the reason and
 * nothing finer, because a message is stored on a delivery row and read by
 * an admin (AC-20).
 */
final class CredentialVault
{
    private const REDACTED = '[redacted]';

    public function __construct(private readonly Container $container) {}

    /**
     * Whether a usable key is configured: the question a write that names
     * credentials asks before it does anything else (AC-112).
     */
    public function isAvailable(): bool
    {
        try {
            $this->encrypter();
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Encrypt a credentials object into the string stored in
     * `channel_configs.credentials`.
     *
     * @param  array<string, string>  $credentials
     *
     * @throws NotificationRefused encryption_unavailable when no usable key is configured
     */
    public function seal(#[SensitiveParameter] array $credentials): string
    {
        try {
            return $this->encrypter()->encryptString(json_encode($credentials, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw NotificationRefused::because(
                NotificationRefusal::EncryptionUnavailable,
                'No encryption key is configured, so credentials cannot be stored.',
                'credentials',
            );
        }
    }

    /**
     * Decrypt the stored string into the object a driver is handed.
     *
     * Every way this can fail, a missing key, a key that matches neither the
     * current nor a previous one, truncated or tampered text, or text that
     * decrypts to something other than an object of strings, is the one
     * refusal `credentials_undecryptable`. Nothing partial is returned.
     *
     * @throws NotificationRefused credentials_undecryptable
     */
    public function open(string $ciphertext): DriverCredentials
    {
        try {
            $decoded = json_decode($this->encrypter()->decryptString($ciphertext), true, 8, JSON_THROW_ON_ERROR);

            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                throw new DecryptException('The credentials are not an object.');
            }

            return new DriverCredentials($decoded);
        } catch (Throwable) {
            throw NotificationRefused::because(
                NotificationRefusal::CredentialsUndecryptable,
                'The stored credentials cannot be decrypted.',
                'credentials',
            );
        }
    }

    /**
     * A driver's error message made safe to store (AC-10): every stored
     * value is replaced with `[redacted]`, **then** the result is truncated
     * to 500 characters, so a value cut by the limit cannot leave a prefix.
     *
     * The longest value goes first, so a value that contains another is
     * replaced whole and leaves no fragment behind.
     */
    public function redact(string $message, DriverCredentials $credentials): string
    {
        // A driver's text is not guaranteed UTF-8, and the column is.
        $message = mb_scrub($message, 'UTF-8');
        $values = [];

        foreach ($credentials->names() as $name) {
            $value = $credentials->get($name);

            if ($value !== null && $value !== '') {
                $values[] = $value;
            }
        }

        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($values as $value) {
            $message = str_replace($value, self::REDACTED, $message);
        }

        return mb_substr($message, 0, Limits::ERROR);
    }

    private function encrypter(): StringEncrypter
    {
        /** @var StringEncrypter $encrypter */
        $encrypter = $this->container->make('encrypter');

        return $encrypter;
    }
}
