<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

/**
 * The widths every notifications string input is validated against (T-040
 * plan Ruling 1 and step 3, the `Flexipos\Finance\Support\Limits` copy,
 * FP-433).
 *
 * **One number, two homes, and a test between them.** Each constant here is
 * also the length a migration declares for the column it is validated for:
 * `NotificationsWidthsTest` reads the five notification migrations and
 * asserts every `string()` and `char()` width equals its constant, so a
 * validator and its column cannot drift (the T-028 review's W-6 class: a
 * validator that accepts what the column cannot store is a refusal discovered
 * at the database).
 *
 * Lengths are counted in characters, never bytes: a value made of multi-byte
 * characters passes at exactly the limit and fails one over.
 */
final class Limits
{
    /** The width of every enum-valued column: channel, category, status, recipient type, priority. */
    public const ENUM = 30;

    /** `notification_templates.key` and `deliveries.template_key`. */
    public const TEMPLATE_KEY = 80;

    /** `notification_templates.locale` and `deliveries.locale`. */
    public const LOCALE = 10;

    /** `notification_templates.subject` and `deliveries.subject`. */
    public const SUBJECT = 255;

    /** `notification_templates.plugin_name`. */
    public const PLUGIN_NAME = 100;

    /** `channel_configs.provider` and `deliveries.provider`. */
    public const PROVIDER = 50;

    /** `channel_configs.from_address` and `deliveries.recipient`: an address snapshot. */
    public const ADDRESS = 191;

    /**
     * `channel_configs.from_address` for the channels that are not e-mail
     * (AC-14): a sender name or short code, 1 to 50 characters. The column is
     * the wider {@see self::ADDRESS}; this is the narrower rule on top of it,
     * so it is not named in the widths map.
     */
    public const SENDER_ID = 50;

    /** `deliveries.provider_ref`: the reference a provider returned. */
    public const PROVIDER_REF = 191;

    /** `deliveries.error_code`. */
    public const ERROR_CODE = 50;

    /** `deliveries.error`: the redacted, truncated driver message (AC-10). */
    public const ERROR = 500;

    /** `deliveries.idempotency_key` (AC-56): the caller's raw key. */
    public const IDEMPOTENCY_KEY = 100;

    /** `deliveries.idempotency_key_hash` and `deliveries.payload_hash`: lower-case hex SHA-256. */
    public const HASH = 64;

    /** `notifications.type`. */
    public const NOTIFICATION_TYPE = 80;

    /** `notifications.title`. */
    public const TITLE = 255;

    /** `notifications.action_url`. */
    public const ACTION_URL = 500;

    /** `notification_consents.source`. */
    public const SOURCE = 50;

    /** `notification_consents.note`. */
    public const NOTE = 255;

    private function __construct() {}
}
