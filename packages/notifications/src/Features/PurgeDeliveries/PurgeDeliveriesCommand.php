<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\PurgeDeliveries;

use Flexipos\Kernel\Tenancy\Contracts\TenantFleet;
use Flexipos\Kernel\Tenancy\Tenancy;
use Flexipos\Notifications\Support\NotificationsSettings;
use Illuminate\Console\Command;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * `php artisan notifications:purge-deliveries` (T-040b B4, B16; C-5, C-6, C-7).
 *
 * The same fleet-sweep shape as `notifications:dispatch-due`: no option
 * visits every serving tenant, `--tenant` (repeatable) visits exactly the
 * named ones. **One tenant's failure does not stop the others**: it is logged
 * with the tenant id and the exception class, and the command exits 1 if any
 * tenant failed.
 *
 * **It fails to start, naming the key,** when `retention_days` or
 * `purge_batch` is outside its range: both are validated before the first
 * tenant is entered, so a typo is one clear error and not one failure per
 * tenant. Only those two keys are read, so an unrelated invalid setting does
 * not stop the purge (C-5). It prints how many deliveries each tenant had
 * expired and deleted.
 *
 * Scheduled daily without overlapping by the provider. **No scheduler runs in
 * production yet (FP-319)**, so until one does, retention is applied only
 * when this command is run by hand.
 */
final class PurgeDeliveriesCommand extends Command
{
    protected $signature = 'notifications:purge-deliveries {--tenant=* : Purge only the named tenants, instead of the whole serving fleet}';

    protected $description = 'Expire stale queued notifications and delete delivered, failed and other finished ones older than the retention period';

    public function handle(
        PurgeDeliveriesHandler $handler,
        NotificationsSettings $settings,
        Tenancy $tenancy,
        TenantFleet $fleet,
        LoggerInterface $logger,
    ): int {
        try {
            $settings->int('retention_days');
            $settings->int('purge_batch');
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
                    static fn (): PurgeDeliveriesResult => $handler->handle(new PurgeDeliveries)
                );

                $this->components->twoColumnDetail($tenantId, "{$result->expired} expired, {$result->deleted} deleted");
            } catch (Throwable $exception) {
                $failed++;
                $exceptionClass = $exception::class;

                $logger->error('Purging deliveries failed for one tenant.', [
                    'tenant_id' => $tenantId,
                    'exception' => $exceptionClass,
                ]);

                $this->components->error("{$tenantId}: {$exceptionClass}");
            }
        }

        if ($tenantIds === []) {
            $this->components->info('No tenant was named and the fleet is empty; nothing was purged.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
