<?php

declare(strict_types=1);

namespace Flexipos\Notifications;

use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Contracts\Access\PermissionDeclaration;
use Flexipos\Contracts\Audit\DeclaresAuditActions;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\DeclaresChannelDrivers;
use Flexipos\Notifications\Drivers\LogDriver;
use Flexipos\Notifications\Drivers\NullDriver;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Illuminate\Support\ServiceProvider;

/**
 * The notifications package's entry point into the host application (T-040).
 *
 * Registered explicitly, last, in `modules/host/bootstrap/providers.php`, the
 * way every other `packages/*` provider is, and **not** a `MODULES` module
 * (plan Ruling 1): in part 2 the customers package resolves
 * `Flexipos\Contracts\Notifications\DeliveryLinks` inside its own handler, so
 * a notifications package that could be left out of `MODULES` would leave an
 * unbound interface behind a customer communication.
 *
 * **It declares only what a step has built.** The ten permission keys and the two
 * drivers are declared now; the audit actions, the send
 * contract, the consumer group and the `notifications:dispatch-due` command
 * arrive with the steps that earn them, in the same change as the code that
 * backs them, so a provider never advertises something nothing implements.
 *
 * Hard constraint carried by this package: nothing here sends a real e-mail
 * or SMS, calls a third-party API or needs a credential. The scope guard
 * (`QaNotificationsScopeGuardTest`) reads the source to prove it.
 */
final class NotificationsServiceProvider extends ServiceProvider implements DeclaresAuditActions, DeclaresChannelDrivers, DeclaresPermissions
{
    /**
     * This package's declared audit actions (T-017 Ruling 3).
     *
     * @return array<string, list<string>>
     */
    public function auditActions(): array
    {
        return [NotificationsAuditActions::MODULE => NotificationsAuditActions::ALL];
    }

    /**
     * The two providers this package ships (AC-4, plan Ruling 3): `log` and
     * `null`, each built once per outbound channel. In-app is not a driver, and
     * no real provider exists.
     *
     * @return list<class-string<ChannelDriver>>
     */
    public function channelDrivers(): array
    {
        return [LogDriver::class, NullDriver::class];
    }

    /**
     * This package's ten keys (AC-104, plan Ruling 5).
     *
     * @return list<PermissionDeclaration>
     */
    public function permissionDeclarations(): array
    {
        return NotificationsPermissions::declarations();
    }
}
