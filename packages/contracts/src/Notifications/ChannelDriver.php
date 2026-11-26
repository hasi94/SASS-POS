<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * A channel provider behind a published interface (AC-6, AC-7).
 *
 * It exposes the channel and provider it serves, the credentials it declares
 * and one send operation, and nothing else: never a model class or a table.
 * Only `log` and `null` exist in T-040; a real provider implements this and
 * is registered through {@see DeclaresChannelDrivers} with no change to the
 * pipeline (AC-4).
 */
interface ChannelDriver
{
    public function channel(): Channel;

    public function provider(): string;

    /**
     * @return list<CredentialField>
     */
    public function credentialFields(): array;

    public function send(OutboundMessage $message, DriverCredentials $credentials): SendResult;
}
