<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendResult;

/**
 * A second driver for the pair (email, log): the duplicate the registry must
 * refuse at sweep time (AC-7). Never registered by any real provider.
 */
final class FixtureEmailLogDriver implements ChannelDriver
{
    public function channel(): Channel
    {
        return Channel::Email;
    }

    public function provider(): string
    {
        return 'log';
    }

    public function credentialFields(): array
    {
        return [];
    }

    public function send(OutboundMessage $message, DriverCredentials $credentials): SendResult
    {
        return SendResult::accepted('fixture:'.$message->clientReference);
    }
}
