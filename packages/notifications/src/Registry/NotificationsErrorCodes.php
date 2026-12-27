<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Registry;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Api\ErrorCode;

/**
 * The error codes this package's HTTP routes may answer (T-040b C-23).
 *
 * **One catalogue entry per refusal reason, built from
 * {@see NotificationRefusal::cases()}.** The status is a `match` with **no
 * default arm**, so a reason added to the enum without a status here is a
 * `UnhandledMatchError` the moment the provider is asked for its codes, and
 * a static-analysis error before that. That is the point: the code
 * vocabulary and the declared codes cannot drift apart, including the two
 * reasons the fix round added (`delivery_corrupt`,
 * `recipient_address_invalid`) and the inbox's `not_found`.
 *
 * **On the wire the code is `notifications.` followed by the reason's value**
 * (the catalogue requires `<module>.<snake_case>` with the module key equal
 * to the prefix); the bare value stays the stable code inside the package.
 *
 * Status rule:
 * - 403: `not_permitted`;
 * - 404: every code ending `_not_found`, and `not_found`;
 * - 409: state conflicts (`*_exists`, `already_*`, `channel_already_active`,
 *   `config_active`, `invalid_transition`, `delivery_expired`,
 *   `idempotency_key_conflict`, `delivery_corrupt`);
 * - 503: `encryption_unavailable`; 500: `credentials_undecryptable`;
 * - 422: every other shape, validation and input-content code, and the codes
 *   only ever stored on a delivery row (declared for completeness).
 *
 * The message is a stable English default derived from the reason, never an
 * exception message: nothing an operator-facing refusal says can reach a
 * client through the catalogue.
 */
final class NotificationsErrorCodes
{
    public const MODULE = 'notifications';

    /**
     * @return list<ErrorCode>
     */
    public static function declarations(): array
    {
        return array_map(
            static fn (NotificationRefusal $reason): ErrorCode => new ErrorCode(
                self::codeFor($reason),
                self::statusFor($reason),
                self::messageFor($reason),
            ),
            NotificationRefusal::cases(),
        );
    }

    /**
     * The wire code for a reason.
     */
    public static function codeFor(NotificationRefusal $reason): string
    {
        return self::MODULE.'.'.$reason->value;
    }

    /**
     * The HTTP status for a reason. No default arm, deliberately.
     */
    public static function statusFor(NotificationRefusal $reason): int
    {
        return match ($reason) {
            NotificationRefusal::NotPermitted => 403,

            NotificationRefusal::ConfigNotFound,
            NotificationRefusal::TemplateNotFound,
            NotificationRefusal::RecipientNotFound,
            NotificationRefusal::DeliveryNotFound,
            NotificationRefusal::NotFound => 404,

            NotificationRefusal::IdempotencyKeyConflict,
            NotificationRefusal::ChannelConfigExists,
            NotificationRefusal::ChannelAlreadyActive,
            NotificationRefusal::ConfigActive,
            NotificationRefusal::AlreadyActive,
            NotificationRefusal::AlreadyInactive,
            NotificationRefusal::TemplateExists,
            NotificationRefusal::InvalidTransition,
            NotificationRefusal::DeliveryExpired,
            NotificationRefusal::DeliveryCorrupt => 409,

            NotificationRefusal::EncryptionUnavailable => 503,

            NotificationRefusal::CredentialsUndecryptable => 500,

            NotificationRefusal::Validation,
            NotificationRefusal::IdempotencyKeyRequired,
            NotificationRefusal::ChannelNotSupported,
            NotificationRefusal::FieldNotSupportedForChannel,
            NotificationRefusal::ActionUrlInvalid,
            NotificationRefusal::NotUpdatableHere,
            NotificationRefusal::PageSizeInvalid,
            NotificationRefusal::CursorInvalid,
            NotificationRefusal::ProviderNotAvailable,
            NotificationRefusal::ChannelNotConfigurable,
            NotificationRefusal::SettingsInvalid,
            NotificationRefusal::SecretInSettings,
            NotificationRefusal::CredentialFieldUnknown,
            NotificationRefusal::CredentialFieldMissing,
            NotificationRefusal::CredentialsNotSupported,
            NotificationRefusal::ChannelNotConfigured,
            NotificationRefusal::TemplateInactive,
            NotificationRefusal::SubjectNotSupported,
            NotificationRefusal::MalformedPlaceholder,
            NotificationRefusal::UndeclaredVariable,
            NotificationRefusal::MissingVariable,
            NotificationRefusal::UnknownVariable,
            NotificationRefusal::InvalidVariable,
            NotificationRefusal::RenderedTooLong,
            NotificationRefusal::RecipientTypeUnsupported,
            NotificationRefusal::ChannelNotSupportedForRecipient,
            NotificationRefusal::CategoryNotAllowedForRecipient,
            NotificationRefusal::RecipientMerged,
            NotificationRefusal::RecipientInactive,
            NotificationRefusal::RecipientNotEligible,
            NotificationRefusal::RecipientAddressMissing,
            NotificationRefusal::RecipientAddressInvalid,
            NotificationRefusal::ConsentMissing,
            NotificationRefusal::ConsentOptedOut,
            NotificationRefusal::DriverNotRegistered,
            NotificationRefusal::DriverError,
            NotificationRefusal::MaxAttemptsExceeded,
            NotificationRefusal::Expired => 422,
        };
    }

    /**
     * The catalogue message: the reason's own words, as a sentence.
     */
    public static function messageFor(NotificationRefusal $reason): string
    {
        return ucfirst(str_replace('_', ' ', $reason->value)).'.';
    }
}
