<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Recipients;

use Flexipos\Contracts\Customers\CustomerContact;
use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\RecipientType;

/**
 * Who may be messaged, on what channel, in which category, and at which
 * address (T-040 AC-51 to AC-53, AC-67, AC-68; plan Ruling 7 steps 3 and 4).
 *
 * **Pure.** The contracts' values go in and a refusal code, or null, comes
 * out: the reads that produce those values (`EmployeeDirectory`,
 * `RoleHolders`, `CustomerContacts`) are the sender's business, so each rule
 * is a table in a test. The same answers are asked again at the attempt
 * (AC-73).
 */
final class RecipientRules
{
    /**
     * @throws NotificationRefused recipient_type_unsupported for anything but `employee` or `customer`, a raw address included
     */
    public static function type(string $value): RecipientType
    {
        $type = RecipientType::tryFrom($value);

        if ($type === null) {
            throw NotificationRefused::because(
                NotificationRefusal::RecipientTypeUnsupported,
                'The recipient type must be employee or customer.',
                'recipient_type',
            );
        }

        return $type;
    }

    /**
     * Whether this kind of recipient can have this channel and category
     * (AC-52, AC-53, D-7, D-41). The channel is checked first.
     *
     * An employee is in-app only and `system` only; a customer is never
     * in-app and never `system`.
     */
    public static function compatibility(RecipientType $recipient, Channel $channel, Category $category): ?NotificationRefusal
    {
        if (($recipient === RecipientType::Employee) !== ($channel === Channel::InApp)) {
            return NotificationRefusal::ChannelNotSupportedForRecipient;
        }

        if (($recipient === RecipientType::Employee) !== ($category === Category::System)) {
            return NotificationRefusal::CategoryNotAllowedForRecipient;
        }

        return null;
    }

    /**
     * An employee, from the two facts the directory gives (AC-51, D-40): not
     * live is `recipient_not_found`; live but outside the acting set (on
     * leave, suspended, resigned, terminated) is `recipient_inactive`.
     */
    public static function employee(bool $live, bool $acting): ?NotificationRefusal
    {
        if (! $live) {
            return NotificationRefusal::RecipientNotFound;
        }

        return $acting ? null : NotificationRefusal::RecipientInactive;
    }

    /**
     * A customer, from the contact the customers package published (AC-51,
     * AC-68, D-17). Order matters: a merge soft-deletes the source, so
     * `recipient_merged` is decided before liveness.
     *
     * Marketing goes only to an `active` customer, so a blocked, inactive or
     * unknown status fails closed.
     */
    public static function customer(?CustomerContact $contact, Category $category): ?NotificationRefusal
    {
        if ($contact === null) {
            return NotificationRefusal::RecipientNotFound;
        }

        if ($contact->mergedIntoId !== null) {
            return NotificationRefusal::RecipientMerged;
        }

        if (! $contact->live) {
            return NotificationRefusal::RecipientNotFound;
        }

        if ($category === Category::Marketing && $contact->status !== 'active') {
            return NotificationRefusal::RecipientNotEligible;
        }

        return null;
    }

    /**
     * The address a customer is reached at on a channel (AC-67): the e-mail
     * for e-mail, the phone for SMS, WhatsApp and push. Null when it is
     * missing or blank; there is no fallback to the other address, and none
     * for in-app, which goes to an employee id.
     */
    public static function address(CustomerContact $contact, Channel $channel): ?string
    {
        $address = match ($channel) {
            Channel::Email => $contact->email,
            Channel::Sms, Channel::Whatsapp, Channel::Push => $contact->phone,
            default => null,
        };

        return $address === null || trim($address) === '' ? null : $address;
    }

    /**
     * Whether an address is unusable as a snapshot: it holds a control character
     * (CR, LF, NUL, DEL, any \p{Cc}) or is not valid UTF-8. Such an address
     * could add a header or a line downstream, so it is never stored (review
     * S-3); the request is recorded `failed` with `recipient_address_invalid`.
     */
    public static function addressIsInvalid(string $address): bool
    {
        return preg_match('/\p{Cc}/u', $address) !== 0;
    }
}
