<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Consent;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\RecipientType;

/**
 * Whether a customer's recorded consent allows a message (T-040 AC-62 to
 * AC-66, D-16).
 *
 * **Fail closed for marketing.** A customer is sent marketing only with a
 * recorded opt-in; transactional is sent unless the customer opted out; an
 * employee is never consulted. A refusal is the code a `suppressed`
 * delivery stores (`consent_missing`, `consent_opted_out`), not an
 * exception. The same rule runs at request time and again at the attempt,
 * the second read under the delivery's lock being the one that decides.
 *
 * Customer status is not consulted here: a blocked or inactive customer is
 * refused marketing earlier, as `recipient_not_eligible` (AC-68).
 */
final class ConsentPolicy
{
    /**
     * Null when the message is allowed, otherwise the reason it is not.
     */
    public static function decide(RecipientType $recipient, Category $category, ?ConsentStatus $recorded): ?NotificationRefusal
    {
        if (! self::consults($recipient, $category)) {
            return null;
        }

        if ($recorded === ConsentStatus::OptedOut) {
            return NotificationRefusal::ConsentOptedOut;
        }

        if ($category === Category::Transactional || $recorded === ConsentStatus::OptedIn) {
            return null;
        }

        return NotificationRefusal::ConsentMissing;
    }

    /**
     * Whether the consent store is read at all: never for an employee.
     */
    public static function consults(RecipientType $recipient, Category $category): bool
    {
        return $recipient === RecipientType::Customer;
    }

    /**
     * The channels a consent may be recorded for (AC-61): the four that
     * leave the system, not in-app.
     *
     * @return list<Channel>
     */
    public static function consentChannels(): array
    {
        return [Channel::Email, Channel::Sms, Channel::Whatsapp, Channel::Push];
    }

    /**
     * The categories a consent may be recorded for (AC-61): `system` is never
     * offered to a customer.
     *
     * @return list<Category>
     */
    public static function consentCategories(): array
    {
        return [Category::Transactional, Category::Marketing];
    }
}
