<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryLinkRefusal;
use Flexipos\Contracts\Notifications\DeliveryLinkRefused;
use Flexipos\Contracts\Notifications\DeliveryLinks;
use Flexipos\Contracts\Notifications\RecipientType;
use Flexipos\Notifications\Support\TenantConnection;
use LogicException;

/**
 * The database answer to {@see DeliveryLinks} (T-040b B14, C-21).
 *
 * It reads the delivery through {@see DeliveryRows::forShare()}, a shared lock,
 * inside the caller's transaction: the retention purge's `delete` waits behind
 * that lock, so a delivery that passed this check cannot vanish before the
 * caller's insert commits. Outside a transaction the lock would be released
 * at once, so it refuses with `LogicException` rather than answer.
 *
 * **Checks, in order**: the delivery exists; it was addressed to this customer;
 * its channel is the one the communication's channel describes. **No status
 * rule** (Q-4): a failed or suppressed delivery may be linked.
 *
 * The channel map is exact: `email` to `email`, `sms` to `sms` and `whatsapp`
 * to `whatsapp`. Every other pair is a mismatch, including a communication
 * channel of `call`, `visit` or `campaign`, and a delivery on `push`,
 * `in_app` or `webhook`.
 */
final class DatabaseDeliveryLinks implements DeliveryLinks
{
    /**
     * @var array<string, Channel>
     */
    private const CHANNEL_MAP = [
        'email' => Channel::Email,
        'sms' => Channel::Sms,
        'whatsapp' => Channel::Whatsapp,
    ];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly DeliveryRows $rows,
    ) {}

    public function assertLinkable(int $deliveryId, string $customerId, string $communicationChannel): void
    {
        if ($this->tenant->get()->transactionLevel() < 1) {
            throw new LogicException('DeliveryLinks::assertLinkable() must run inside the caller\'s transaction, so its shared lock holds until the insert commits.');
        }

        $row = $this->rows->forShare($deliveryId);

        if ($row === null) {
            throw DeliveryLinkRefused::because(DeliveryLinkRefusal::DeliveryNotFound, 'No delivery has that id.');
        }

        if ((string) $row->recipient_type !== RecipientType::Customer->value
            || strtoupper((string) $row->recipient_id) !== strtoupper($customerId)) {
            throw DeliveryLinkRefused::because(DeliveryLinkRefusal::DeliveryCustomerMismatch, 'The delivery was not addressed to this customer.');
        }

        $expected = self::CHANNEL_MAP[$communicationChannel] ?? null;

        if ($expected === null || $expected->value !== (string) $row->channel) {
            throw DeliveryLinkRefused::because(DeliveryLinkRefusal::DeliveryChannelMismatch, 'The delivery was not sent on the communication\'s channel.');
        }
    }
}
