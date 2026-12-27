<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * Why {@see DeliveryLinks} refused to let a customer communication name a
 * delivery (T-040b B14).
 *
 * Kept out of {@see NotificationRefusal} on purpose: that enum is the
 * vocabulary of the notification slices, and these three are refusals of a
 * **link** made by another module's write. Customers lets one of these
 * propagate unwrapped, so its caller switches on a code that is stable across
 * both packages.
 */
enum DeliveryLinkRefusal: string
{
    /** No delivery holds that id (it never existed, or the retention purge removed it). */
    case DeliveryNotFound = 'delivery_not_found';

    /** The delivery was addressed to someone other than the communication's customer. */
    case DeliveryCustomerMismatch = 'delivery_customer_mismatch';

    /** The delivery travelled on a channel the communication's channel does not describe. */
    case DeliveryChannelMismatch = 'delivery_channel_mismatch';
}
