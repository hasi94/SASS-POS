<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * Implemented by a package's service provider to declare the
 * {@see ChannelDriver} classes it provides (AC-4, plan Ruling 3).
 *
 * The same shape as `DeclaresAuditActions` and `DeclaresEventConsumers`: the
 * driver registry sweeps the loaded providers rather than listing other
 * packages.
 */
interface DeclaresChannelDrivers
{
    /**
     * @return list<class-string<ChannelDriver>>
     */
    public function channelDrivers(): array;
}
