<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Channels;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\CredentialField;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Support\Fields;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\Limits;
use SensitiveParameter;

/**
 * Pure parsing of a channel-config create or update body (T-040 plan step 5;
 * AC-3, AC-5, AC-12 to AC-16, AC-18, AC-22, AC-113, AC-118).
 *
 * No database and no container. A refusal is whole-request: the first rule
 * that fails throws, and nothing is trimmed, truncated or coerced.
 */
final class ChannelConfigInput
{
    /** @var list<string> */
    public const CREATE_FIELDS = ['channel', 'provider', 'from_address', 'settings', 'is_active', 'daily_limit', 'credentials'];

    /** @var list<string> */
    public const UPDATE_FIELDS = ['from_address', 'settings', 'daily_limit', 'credentials'];

    public const DAILY_LIMIT_MAX = 1000000;

    public const SETTINGS_MAX_KEYS = 20;

    public const SETTINGS_MAX_VALUE = 200;

    public const SETTINGS_MAX_JSON = 4000;

    /** A bound on one stored credential value; the spec names none, and the column is TEXT. */
    public const CREDENTIAL_MAX_VALUE = 2000;

    /** A settings key containing any of these, in any case, names a secret (AC-16, widened by review S-4: pass, pwd, auth, bearer, sid, api). A heuristic: it also refuses an innocent key such as `capital` or `inside`. */
    private const SECRET_WORDS = '/secret|password|token|key|credential|pass|pwd|auth|bearer|sid|api/i';

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws NotificationRefused
     */
    public static function create(#[SensitiveParameter] array $body): ChannelConfigDraft
    {
        Fields::only($body, self::CREATE_FIELDS);

        $channel = Input::enum($body['channel'] ?? null, Channel::class, 'channel');
        ProviderPolicy::assertConfigurable($channel);

        $provider = $body['provider'] ?? null;

        if (! is_string($provider)) {
            throw NotificationRefused::validation('provider', 'The provider must be a string.');
        }

        if (! ProviderPolicy::isAvailable($provider)) {
            throw NotificationRefused::because(
                NotificationRefusal::ProviderNotAvailable,
                'That provider is not available.',
                'provider',
            );
        }

        $settings = array_key_exists('settings', $body) && $body['settings'] !== null
            ? self::settings($body['settings'])
            : null;

        return new ChannelConfigDraft(
            $channel,
            $provider,
            self::fromAddress($body['from_address'] ?? null, $channel),
            $settings,
            array_key_exists('is_active', $body) ? Input::flag($body['is_active'], 'is_active') : false,
            self::dailyLimit($body['daily_limit'] ?? null),
            isset($body['credentials']),
            $body['credentials'] ?? null,
        );
    }

    /**
     * Parse an update against the channel the config already has.
     *
     * `is_active` and every immutable column are refused here, all named
     * together (AC-22, AC-118); an empty body is refused because it would
     * change nothing.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws NotificationRefused
     */
    public static function update(#[SensitiveParameter] array $body, Channel $channel): ChannelConfigPatch
    {
        if ($body === []) {
            throw NotificationRefused::because(NotificationRefusal::Validation, 'The update names no field.');
        }

        Fields::only($body, self::UPDATE_FIELDS, notUpdatable: ['is_active']);

        $changes = [];

        if (array_key_exists('from_address', $body)) {
            $changes['from_address'] = self::fromAddress($body['from_address'], $channel);
        }

        if (array_key_exists('settings', $body)) {
            $changes['settings'] = $body['settings'] === null ? null : self::settings($body['settings']);
        }

        if (array_key_exists('daily_limit', $body)) {
            $changes['daily_limit'] = self::dailyLimit($body['daily_limit']);
        }

        return new ChannelConfigPatch(
            $changes,
            array_key_exists('credentials', $body),
            $body['credentials'] ?? null,
        );
    }

    /**
     * The sender address of a config (AC-14).
     *
     * E-mail: one bare, syntactically valid address of at most 191
     * characters, with no display name, no comma, no quote, no whitespace and
     * no control character. Every other channel: 1 to 50 characters with no
     * control character. Optional everywhere, and never trimmed.
     *
     * @throws NotificationRefused
     */
    public static function fromAddress(mixed $value, Channel $channel): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($channel !== Channel::Email) {
            return Input::string($value, 1, Limits::SENDER_ID, 'from_address');
        }

        $address = Input::string($value, 1, Limits::ADDRESS, 'from_address');

        if (preg_match('/[\s,<>"]/', $address) === 1 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw NotificationRefused::validation('from_address', 'The from_address must be one plain e-mail address.');
        }

        return $address;
    }

    /**
     * Null (unlimited) or a whole number from 1 to 1,000,000 (AC-15).
     *
     * @throws NotificationRefused
     */
    public static function dailyLimit(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return Input::integer($value, 1, self::DAILY_LIMIT_MAX, 'daily_limit');
    }

    /**
     * A JSON object of at most 20 keys, each value a string of at most 200
     * characters, a boolean or an integer, serialised at most 4,000
     * characters (AC-16). A key naming a secret is refused apart from the
     * shape, so the caller can tell a wrong shape from a misplaced secret.
     *
     * @return array<string, string|int|bool>
     *
     * @throws NotificationRefused settings_invalid, secret_in_settings
     */
    public static function settings(mixed $value): array
    {
        if (! is_array($value)) {
            throw self::settingsInvalid('The settings must be an object.');
        }

        if ($value === []) {
            return [];
        }

        if (array_is_list($value)) {
            throw self::settingsInvalid('The settings must be an object, not a list.');
        }

        if (count($value) > self::SETTINGS_MAX_KEYS) {
            throw self::settingsInvalid('The settings may hold at most '.self::SETTINGS_MAX_KEYS.' keys.');
        }

        $secrets = [];

        foreach (array_keys($value) as $key) {
            if (! is_string($key) || preg_match('//u', $key) !== 1) {
                throw self::settingsInvalid('Every settings key must be a UTF-8 string.');
            }

            if (preg_match(self::SECRET_WORDS, $key) === 1) {
                $secrets[] = $key;
            }
        }

        if ($secrets !== []) {
            throw NotificationRefused::because(
                NotificationRefusal::SecretInSettings,
                'Settings never hold a secret; a key names one.',
                'settings',
                ['keys' => $secrets],
            );
        }

        foreach ($value as $entry) {
            if (is_bool($entry) || is_int($entry)) {
                continue;
            }

            if (is_string($entry) && preg_match('//u', $entry) === 1 && mb_strlen($entry) <= self::SETTINGS_MAX_VALUE) {
                continue;
            }

            throw self::settingsInvalid('Every settings value must be a string of at most '.self::SETTINGS_MAX_VALUE.' characters, a boolean or an integer.');
        }

        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false || mb_strlen($json) > self::SETTINGS_MAX_JSON) {
            throw self::settingsInvalid('The settings may serialise to at most '.self::SETTINGS_MAX_JSON.' characters.');
        }

        /** @var array<string, string|int|bool> $value */
        return $value;
    }

    /**
     * Credentials against the fields the resolved driver declares (AC-18).
     *
     * A driver that declares none refuses any credentials. Otherwise the body
     * must be a non-empty object of string values, every key declared and
     * every required field present; each offender is named together.
     *
     * @param  list<CredentialField>  $declared
     * @return array<string, string>
     *
     * @throws NotificationRefused credentials_not_supported, credential_field_unknown,
     *                             credential_field_missing, validation
     */
    public static function credentials(#[SensitiveParameter] mixed $value, array $declared): array
    {
        if ($declared === []) {
            throw NotificationRefused::because(
                NotificationRefusal::CredentialsNotSupported,
                'This provider takes no credentials.',
                'credentials',
            );
        }

        if (! is_array($value) || $value === [] || array_is_list($value)) {
            throw NotificationRefused::validation('credentials', 'The credentials must be a non-empty object.');
        }

        $names = array_map(static fn (CredentialField $field): string => $field->name, $declared);
        $unknown = array_values(array_filter(
            array_map('strval', array_keys($value)),
            static fn (string $key): bool => ! in_array($key, $names, true),
        ));

        if ($unknown !== []) {
            // The caller's key names are never echoed: a secret pasted as a key would
            // reach the response and the logs. The count and the declared names are enough.
            throw NotificationRefused::because(
                NotificationRefusal::CredentialFieldUnknown,
                count($unknown).' credential field(s) are not declared by the provider; the declared fields are: '.implode(', ', $names).'.',
                'credentials',
                ['count' => count($unknown), 'declared' => $names],
            );
        }

        $missing = [];

        foreach ($declared as $field) {
            if ($field->required && ! array_key_exists($field->name, $value)) {
                $missing[] = $field->name;
            }
        }

        if ($missing !== []) {
            throw NotificationRefused::because(
                NotificationRefusal::CredentialFieldMissing,
                'These required credential fields are missing: '.implode(', ', $missing).'.',
                'credentials',
                ['fields' => $missing],
            );
        }

        $clean = [];

        foreach ($value as $name => $secret) {
            if (! is_string($secret) || $secret === '' || preg_match('//u', $secret) !== 1 || mb_strlen($secret) > self::CREDENTIAL_MAX_VALUE) {
                throw NotificationRefused::validation('credentials', 'Every credential value must be a non-empty string of at most '.self::CREDENTIAL_MAX_VALUE.' characters.');
            }

            $clean[(string) $name] = $secret;
        }

        return $clean;
    }

    private static function settingsInvalid(string $message): NotificationRefused
    {
        return NotificationRefused::because(NotificationRefusal::SettingsInvalid, $message, 'settings');
    }
}
