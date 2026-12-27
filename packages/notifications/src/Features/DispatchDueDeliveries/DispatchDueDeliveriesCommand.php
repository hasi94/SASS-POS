<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DispatchDueDeliveries;

use Flexipos\Kernel\Tenancy\Contracts\TenantFleet;
use Flexipos\Kernel\Tenancy\Tenancy;
use Flexipos\Notifications\Support\NotificationsSettings;
use Illuminate\Console\Command;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * `php artisan notifications:dispatch-due` (T-040 plan Ruling 11, AC-59,
 * AC-60, AC-116).
 *
 * The fleet-sweep shape of `audit:archive`: no option visits every serving
 * tenant, `--tenant` (repeatable) visits exactly the named ones. **One
 * tenant's failure does not stop the others**: it is logged with the tenant id
 * and the exception class, and the command exits 1 if any tenant failed.
 *
 * **It fails to start, naming the key,** when `dispatch_batch` or
 * `redispatch_after_seconds` is outside its range (AC-60): both are validated
 * before the first tenant is entered, so a typo is one clear error and not one
 * failure per tenant. It prints how many deliveries each tenant requeued and
 * writes no audit row.
 *
 * Scheduled every minute without overlapping by the provider. **No scheduler
 * runs in production yet (FP-319)**, so until one does, retries, deferrals and
 * lost-event recovery fire only in tests and when this command is run by hand.
 */
final class DispatchDueDeliveriesCommand extends Command
{
    protected $signature = 'notifications:dispatch-due {--tenant=* : Dispatch only the named tenants, instead of the whole serving fleet}';

    protected $description = 'Write a fresh delivery event for every due queued notification whose event is lost, retried or deferred';

    public function handle(
        DispatchDueDeliveriesHandler $handler,
        NotificationsSettings $settings,
        Tenancy $tenancy,
        TenantFleet $fleet,
        LoggerInterface $logger,
    ): int {
        try {
            $settings->int('dispatch_batch');
            $settings->int('redispatch_after_seconds');
        } catch (LogicException $invalid) {
            $this->components->error($invalid->getMessage());

            return self::FAILURE;
        }

        /** @var list<string> $named */
        $named = $this->option('tenant');

        $tenantIds = $named === [] ? $fleet->servingTenantIds() : $named;

        $failed = 0;

        foreach ($tenantIds as $tenantId) {
            try {
                // No purpose named: `Tenancy::run()` defaults to Serving, and this
                // package may not depend on `TenantConnectionPurpose` (deptrac).
                $result = $tenancy->run(
                    $tenantId,
                    static fn (): DispatchDueDeliveriesResult => $handler->handle(new DispatchDueDeliveries)
                );

                $this->components->twoColumnDetail($tenantId, "{$result->requeued} requeued");
            } catch (Throwable $exception) {
                $failed++;
                $exceptionClass = $exception::class;

                $logger->error('Dispatching due notifications failed for one tenant.', [
                    'tenant_id' => $tenantId,
                    'exception' => $exceptionClass,
                ]);

                $this->components->error("{$tenantId}: {$exceptionClass}");
            }
        }

        if ($tenantIds === []) {
            $this->components->info('No tenant was named and the fleet is empty; nothing was dispatched.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
