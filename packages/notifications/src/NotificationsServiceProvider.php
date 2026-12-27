<?php

declare(strict_types=1);

namespace Flexipos\Notifications;

use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Contracts\Access\PermissionDeclaration;
use Flexipos\Contracts\Audit\DeclaresAuditActions;
use Flexipos\Contracts\Events\DeclaresEventConsumers;
use Flexipos\Contracts\Events\EventConsumer;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\DeclaresChannelDrivers;
use Flexipos\Contracts\Notifications\DeliveryLinks;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Kernel\Api\DeclaresErrorCodes;
use Flexipos\Kernel\Api\ErrorCode;
use Flexipos\Notifications\Deliveries\DatabaseDeliveryLinks;
use Flexipos\Notifications\Drivers\LogDriver;
use Flexipos\Notifications\Drivers\NullDriver;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveriesCommand;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveriesCommand;
use Flexipos\Notifications\Pipeline\DatabaseNotificationSender;
use Flexipos\Notifications\Pipeline\DeliveryRequestedConsumer;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsErrorCodes;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Illuminate\Console\Scheduling\Schedule;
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
final class NotificationsServiceProvider extends ServiceProvider implements DeclaresAuditActions, DeclaresChannelDrivers, DeclaresErrorCodes, DeclaresEventConsumers, DeclaresPermissions
{
    /**
     * The published send contract (T-040 AC-49), answered by the database
     * pipeline. Bound with `bind()`, not `singleton()`: the handlers behind it
     * are cheap, and a test that swaps a collaborator in the container must be
     * seen by the next resolution.
     */
    public function register(): void
    {
        $this->app->bind(NotificationSender::class, DatabaseNotificationSender::class);

        // The published link check (T-040b B14): customers resolves this
        // interface in its own handler and never reads `deliveries` itself.
        $this->app->bind(DeliveryLinks::class, DatabaseDeliveryLinks::class);

        if ($this->app->runningInConsole()) {
            $this->commands([DispatchDueDeliveriesCommand::class, PurgeDeliveriesCommand::class]);
        }
    }

    /**
     * The sweep that wakes retries, deferrals and lost events (T-040 AC-59):
     * every minute, without overlapping a run that is still going. The overlap
     * lock expires after 10 minutes, not the 24-hour default, so a run killed
     * mid-way cannot silence the sweep for a day. **No
     * scheduler runs in production yet (FP-319)**, so this inherits that: until
     * one does, it fires only in tests and when the command is run by hand.
     */
    public function boot(): void
    {
        // The tenant routes of T-040b: `loadRoutesFrom()` keeps the file that
        // declares them beside the provider that decides they exist, and is
        // route-cache aware (the way the organization package mounts its own).
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        $this->app->booted(function (): void {
            /** @var Schedule $schedule */
            $schedule = $this->app->make(Schedule::class);

            $schedule->command(DispatchDueDeliveriesCommand::class)
                ->everyMinute()
                ->withoutOverlapping(10);

            // The retention purge (T-040b B4): daily, never overlapping, the lock
            // expiring after 60 minutes (D-75: never the 24-hour default). It is
            // as inert as the sweep above until a scheduler runs (FP-319).
            $schedule->command(PurgeDeliveriesCommand::class)
                ->daily()
                ->withoutOverlapping(60);
        });
    }

    /**
     * Every refusal reason as a catalogue entry (T-040b C-23), built from the
     * enum with no default arm so a reason without a declared status cannot
     * ship.
     *
     * @return array<string, list<ErrorCode>>
     */
    public function errorCodes(): array
    {
        return [NotificationsErrorCodes::MODULE => NotificationsErrorCodes::declarations()];
    }

    /**
     * The one consumer group this package runs, `notifications` (AC-58).
     *
     * @return list<class-string<EventConsumer>>
     */
    public function eventConsumers(): array
    {
        return [DeliveryRequestedConsumer::class];
    }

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
