<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\CredentialField;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendResult;
use RuntimeException;

/**
 * A driver that always throws, and whose exception message echoes whatever a
 * test puts in `$message` (T-040 plan step 15, AC-10): the way a careless
 * real driver puts a credential or an address into an exception. Provider
 * `acme_throw` on the e-mail channel.
 */
final class ThrowingDriver implements ChannelDriver
{
    public const PROVIDER = 'acme_throw';

    public static string $message = 'The provider refused the call.';

    public static int $calls = 0;

    public static function reset(): void
    {
        self::$message = 'The provider refused the call.';
        self::$calls = 0;
    }

    public function channel(): Channel
    {
        return Channel::Email;
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @return list<CredentialField>
     */
    public function credentialFields(): array
    {
        return [];
    }

    public function send(OutboundMessage $message, DriverCredentials $credentials): SendResult
    {
        self::$calls++;

        throw new RuntimeException(self::$message);
    }
}
