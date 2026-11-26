<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\CredentialField;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendResult;
use Throwable;

/**
 * A driver whose answer, per call, a test scripts (T-040 plan step 15, AC-10,
 * AC-75, AC-76): the e-mail channel under the provider `acme_mail`, which no
 * real provider owns. Registered through `FixtureDriverProvider`, never by a
 * shipped provider.
 *
 * Statics, because the registry builds a driver through the container on every
 * lookup: `reset()` in a test's `beforeEach`, `script()` to queue answers (a
 * `SendResult` is returned, a `Throwable` is thrown, an empty queue is an
 * accepted send), `$calls` to count and inspect.
 */
final class ScriptedDriver implements ChannelDriver
{
    public const PROVIDER = 'acme_mail';

    /** @var list<SendResult|Throwable> */
    public static array $queue = [];

    /** @var list<array{message: OutboundMessage, credentials: DriverCredentials}> */
    public static array $calls = [];

    /** Called at the start of every send, so a test can trace the order of events. */
    public static ?\Closure $onSend = null;

    public static function reset(): void
    {
        self::$onSend = null;
        self::$queue = [];
        self::$calls = [];
    }

    public static function script(SendResult|Throwable ...$answers): void
    {
        foreach ($answers as $answer) {
            self::$queue[] = $answer;
        }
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
        return [new CredentialField('api_key', false)];
    }

    public function send(OutboundMessage $message, DriverCredentials $credentials): SendResult
    {
        if (self::$onSend !== null) {
            (self::$onSend)();
        }

        self::$calls[] = ['message' => $message, 'credentials' => $credentials];

        $next = array_shift(self::$queue);

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next ?? SendResult::accepted('scripted:'.$message->clientReference);
    }
}
