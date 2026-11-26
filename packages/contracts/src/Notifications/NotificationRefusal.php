<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * The closed refusal vocabulary {@see NotificationRefused} carries (T-040
 * spec, plan section 0.2).
 *
 * One vocabulary for the whole package, so a client switches on one set of
 * stable snake_case codes. It also holds the codes a delivery row stores in
 * `error_code` (`consent_missing`, `driver_error`, `expired` and the rest),
 * because the same words describe a refusal at the door and a failure at the
 * attempt. T-040b's link reasons live in `DeliveryLinkRefused`, not here.
 */
enum NotificationRefusal: string
{
    // Shape and generic.

    /** A field is missing, of the wrong type, out of range, over-long, or not accepted here. */
    case Validation = 'validation';
    case IdempotencyKeyRequired = 'idempotency_key_required';
    case IdempotencyKeyConflict = 'idempotency_key_conflict';
    case ChannelNotSupported = 'channel_not_supported';
    case FieldNotSupportedForChannel = 'field_not_supported_for_channel';
    case ActionUrlInvalid = 'action_url_invalid';
    case NotUpdatableHere = 'not_updatable_here';
    case NotPermitted = 'not_permitted';
    case PageSizeInvalid = 'page_size_invalid';
    case CursorInvalid = 'cursor_invalid';

    // Providers, configurations and secrets.
    case ProviderNotAvailable = 'provider_not_available';
    case ChannelConfigExists = 'channel_config_exists';
    case ChannelNotConfigurable = 'channel_not_configurable';
    case ChannelAlreadyActive = 'channel_already_active';
    case SettingsInvalid = 'settings_invalid';
    case SecretInSettings = 'secret_in_settings';
    case CredentialFieldUnknown = 'credential_field_unknown';
    case CredentialFieldMissing = 'credential_field_missing';
    case CredentialsNotSupported = 'credentials_not_supported';
    case CredentialsUndecryptable = 'credentials_undecryptable';
    case EncryptionUnavailable = 'encryption_unavailable';
    case ConfigActive = 'config_active';
    case ConfigNotFound = 'config_not_found';
    case ChannelNotConfigured = 'channel_not_configured';
    case AlreadyActive = 'already_active';
    case AlreadyInactive = 'already_inactive';

    // Templates and rendering.
    case TemplateExists = 'template_exists';
    case TemplateNotFound = 'template_not_found';
    case TemplateInactive = 'template_inactive';
    case SubjectNotSupported = 'subject_not_supported';
    case MalformedPlaceholder = 'malformed_placeholder';
    case UndeclaredVariable = 'undeclared_variable';
    case MissingVariable = 'missing_variable';
    case UnknownVariable = 'unknown_variable';
    case InvalidVariable = 'invalid_variable';
    case RenderedTooLong = 'rendered_too_long';

    // Recipients and consent.
    case RecipientTypeUnsupported = 'recipient_type_unsupported';
    case ChannelNotSupportedForRecipient = 'channel_not_supported_for_recipient';
    case CategoryNotAllowedForRecipient = 'category_not_allowed_for_recipient';
    case RecipientNotFound = 'recipient_not_found';
    case RecipientMerged = 'recipient_merged';
    case RecipientInactive = 'recipient_inactive';
    case RecipientNotEligible = 'recipient_not_eligible';
    case RecipientAddressMissing = 'recipient_address_missing';
    case RecipientAddressInvalid = 'recipient_address_invalid';
    case ConsentMissing = 'consent_missing';
    case ConsentOptedOut = 'consent_opted_out';

    // Delivery lifecycle.
    case InvalidTransition = 'invalid_transition';
    case DeliveryNotFound = 'delivery_not_found';
    case DeliveryExpired = 'delivery_expired';
    case DriverNotRegistered = 'driver_not_registered';
    case DriverError = 'driver_error';
    case MaxAttemptsExceeded = 'max_attempts_exceeded';
    case DeliveryCorrupt = 'delivery_corrupt';
    case Expired = 'expired';

    // The inbox (T-040b): a notification that is not there, or not the caller's own.
    // One answer for both, so existence is not disclosed.
    case NotFound = 'not_found';
}
