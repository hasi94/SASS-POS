<?php

declare(strict_types=1);

namespace Flexipos\Notifications;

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
 * **Nothing is declared yet.** The send contract, the audit actions, the ten
 * permission keys, the consumer group, the driver declarations and the
 * `notifications:dispatch-due` command arrive with the steps that earn them,
 * in the same change as the registries that hold them, so a provider never
 * advertises something no code backs.
 *
 * Hard constraint carried by this package: nothing here sends a real e-mail
 * or SMS, calls a third-party API or needs a credential. The scope guard
 * (`QaNotificationsScopeGuardTest`) reads the source to prove it.
 */
final class NotificationsServiceProvider extends ServiceProvider {}
