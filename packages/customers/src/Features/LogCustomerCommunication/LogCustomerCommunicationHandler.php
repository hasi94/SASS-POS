<?php

declare(strict_types=1);

namespace Flexipos\Customers\Features\LogCustomerCommunication;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\DeliveryLinks;
use Flexipos\Customers\Exceptions\CustomersRefused;
use Flexipos\Customers\Registry\CustomersAuditActions;
use Flexipos\Customers\Support\Fields;
use Flexipos\Customers\Support\Identifier;
use Flexipos\Customers\Support\Lookup;
use Flexipos\Customers\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;

/**
 * Log a customer communication (T-028 plan Ruling 8, AC-35). A
 * communication has no update: it is a log of what happened, not an
 * editable record.
 */
final class LogCustomerCommunicationHandler
{
    public const ACTION = 'customer_communication_logged';

    public const CHANNELS = ['call', 'email', 'sms', 'whatsapp', 'visit', 'campaign'];

    public const DIRECTIONS = ['in', 'out'];

    public const FIELDS = ['customer_id', 'channel', 'direction', 'subject', 'body', 'campaign_ref', 'employee_id', 'occurred_at', 'delivery_id'];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
        private readonly DeliveryLinks $deliveryLinks,
    ) {}

    public function handle(LogCustomerCommunication $command): LogCustomerCommunicationResult
    {
        $fields = $command->fields;

        Fields::only($fields, self::FIELDS);

        $customerId = Identifier::fold(Fields::requiredText($fields, 'customer_id', 26), 'customer_id');
        $channel = Fields::enum($fields, 'channel', self::CHANNELS, null);

        if ($channel === null) {
            throw CustomersRefused::validation('The channel is required and must be one of: '.implode(', ', self::CHANNELS).'.');
        }

        $direction = Fields::enum($fields, 'direction', self::DIRECTIONS, null);

        if ($direction === null) {
            throw CustomersRefused::validation('The direction is required and must be one of: '.implode(', ', self::DIRECTIONS).'.');
        }

        $subject = Fields::optionalText($fields, 'subject', 255);
        $body = Fields::optionalText($fields, 'body', 65535);
        $campaignRef = Fields::optionalText($fields, 'campaign_ref', 100);
        $employeeId = Identifier::foldNullable(Fields::has($fields, 'employee_id') ? $fields['employee_id'] : null, 'employee_id');
        $deliveryId = $this->deliveryId($fields, $direction);

        $connection = $this->tenant->get();

        return $connection->transaction(function () use (
            $connection, $command, $customerId, $channel, $direction, $subject, $body, $campaignRef, $employeeId, $deliveryId, $fields,
        ): LogCustomerCommunicationResult {
            Lookup::any($connection, 'customers', $customerId, 'customer');

            if ($employeeId !== null && $connection->table('employees')->where('id', $employeeId)->first() === null) {
                throw CustomersRefused::notFound("No employee has id [{$employeeId}].");
            }

            // The link is checked under a shared lock inside this transaction,
            // so the retention purge cannot remove the delivery before the
            // insert below commits (T-040b B9).
            if ($deliveryId !== null) {
                $this->deliveryLinks->assertLinkable($deliveryId, $customerId, $channel);
            }

            $now = $this->clock->timestamp();
            $occurredAt = Fields::has($fields, 'occurred_at') ? Fields::optionalText($fields, 'occurred_at', 29) : $now;
            $occurredAt ??= $now;
            $communicationId = (string) Str::ulid();

            $connection->table('customer_communications')->insert([
                'id' => $communicationId,
                'created_at' => $now,
                'updated_at' => $now,
                'customer_id' => $customerId,
                'channel' => $channel,
                'direction' => $direction,
                'subject' => $subject,
                'body' => $body,
                'campaign_ref' => $campaignRef,
                'employee_id' => $employeeId,
                'occurred_at' => $occurredAt,
                'delivery_id' => $deliveryId,
            ]);

            $row = $connection->table('customer_communications')->where('id', $communicationId)->first();

            $this->audit->record(
                CustomersAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'customer_communication',
                $communicationId,
                null,
                $row === null ? null : (array) $row,
            );

            return new LogCustomerCommunicationResult($communicationId);
        });
    }

    /**
     * The submitted `delivery_id`: null when absent or an explicit null (the
     * way `employee_id` is read), otherwise a whole number of at least 1.
     * Checked here, so a wrong type is refused with this package's own
     * `validation` (T-040b C-22); `Fields` has no integer helper for it.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws CustomersRefused validation for a wrong type or value; delivery_requires_outbound for an inbound one
     */
    private function deliveryId(array $fields, string $direction): ?int
    {
        $value = Fields::has($fields, 'delivery_id') ? $fields['delivery_id'] : null;

        if ($value === null) {
            return null;
        }

        if (! is_int($value) || $value < 1) {
            throw CustomersRefused::validation('The delivery_id must be a whole number of at least 1.');
        }

        if ($direction !== 'out') {
            throw CustomersRefused::deliveryRequiresOutbound('A communication that names a delivery_id must be outbound.');
        }

        return $value;
    }
}
