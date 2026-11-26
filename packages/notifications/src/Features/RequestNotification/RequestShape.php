<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RequestNotification;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\Priority;
use Flexipos\Notifications\Deliveries\PayloadHash;
use Flexipos\Notifications\Rendering\VariableRules;
use Flexipos\Notifications\Rendering\VariableType;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\Limits;
use Flexipos\Notifications\Templates\TemplateInput;
use JsonException;

/**
 * Step 1 of the fixed order: the shape of every request field (T-040 plan
 * Ruling 7, AC-49, AC-50, AC-53, AC-56, AC-84, AC-85, AC-114).
 *
 * **Pure: no database, no container.** The first rule that fails throws, naming
 * the field, so a request that is malformed is refused before any replay check
 * or any read. Nothing is trimmed, case-folded or coerced: `Email`, `EN` and
 * ` high` are refused (AC-13 style), because every enumerated field arrives as
 * a string precisely so that a non-matching value can be refused by name.
 *
 * What is **not** checked here, on purpose: the recipient type (an unsupported
 * type is `recipient_type_unsupported` at step 3, after the replay check), and
 * everything that needs a read (existence, template, variables, config,
 * consent, address).
 */
final class RequestShape
{
    public const DATA_MAX_ENTRIES = 20;

    public const DATA_MAX_CHARACTERS = 4000;

    /**
     * @throws NotificationRefused
     */
    public static function parse(NotificationRequest $request): ParsedRequest
    {
        if (! PayloadHash::validKey($request->idempotencyKey)) {
            throw NotificationRefused::because(
                NotificationRefusal::IdempotencyKeyRequired,
                'The idempotency key must be 1 to '.Limits::IDEMPOTENCY_KEY.' printable ASCII characters.',
                'idempotency_key',
            );
        }

        $templateKey = TemplateInput::key($request->templateKey, 'template_key');

        $channel = Input::enum($request->channel, Channel::class, 'channel');

        if (! $channel->isSendable()) {
            throw NotificationRefused::because(NotificationRefusal::ChannelNotSupported, 'The channel is not supported yet.', 'channel');
        }

        $locale = $request->locale === null ? null : TemplateInput::locale($request->locale);
        $category = Input::enum($request->category, Category::class, 'category');
        $recipientId = Input::id($request->recipientId, 'recipient_id');
        $sourceEventId = $request->sourceEventId === null ? null : Input::id($request->sourceEventId, 'source_event_id');

        $inApp = self::inApp($channel, $request);

        self::encodable($request->variables, 'variables');

        $normalised = new NotificationRequest(
            $templateKey,
            $channel->value,
            $locale,
            $request->recipientType,
            $recipientId,
            $category->value,
            $request->variables,
            $request->idempotencyKey,
            $sourceEventId,
            $request->priority,
            $request->data,
            $request->actionUrl,
        );

        return new ParsedRequest(
            $normalised,
            $channel,
            $category,
            $locale ?? PayloadHash::DEFAULT_LOCALE,
            $inApp,
            PayloadHash::keyDigest($request->idempotencyKey),
            PayloadHash::of($normalised),
        );
    }

    /**
     * The in-app carrier, or null off `in_app`, where naming any of the three
     * fields is refused together (AC-84).
     *
     * @return array{priority: string, data: array<string, mixed>|null, action_url: string|null}|null
     *
     * @throws NotificationRefused
     */
    private static function inApp(Channel $channel, NotificationRequest $request): ?array
    {
        if ($channel !== Channel::InApp) {
            $named = [];

            foreach (['priority' => $request->priority, 'data' => $request->data, 'action_url' => $request->actionUrl] as $field => $value) {
                if ($value !== null) {
                    $named[] = $field;
                }
            }

            if ($named !== []) {
                throw NotificationRefused::because(
                    NotificationRefusal::FieldNotSupportedForChannel,
                    'These fields are only accepted for in_app: '.implode(', ', $named).'.',
                    $named[0],
                    ['fields' => $named],
                );
            }

            return null;
        }

        $priority = $request->priority === null
            ? Priority::Normal
            : Input::enum($request->priority, Priority::class, 'priority');

        return [
            'priority' => $priority->value,
            'data' => $request->data === null ? null : self::data($request->data),
            'action_url' => $request->actionUrl === null ? null : self::actionUrl($request->actionUrl),
        ];
    }

    /**
     * A JSON object of at most 20 scalar entries and 4,000 serialised
     * characters, with no entry that is itself an array or object (AC-84).
     * Stored as given and never rendered as a template.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws NotificationRefused
     */
    private static function data(array $data): array
    {
        if ($data !== [] && array_is_list($data)) {
            throw NotificationRefused::validation('data', 'The data must be an object, not a list.');
        }

        if (count($data) > self::DATA_MAX_ENTRIES) {
            throw NotificationRefused::validation('data', 'The data may hold at most '.self::DATA_MAX_ENTRIES.' entries.');
        }

        $clean = [];

        foreach ($data as $name => $value) {
            if (! is_string($name) || $name === '') {
                throw NotificationRefused::validation('data', 'Every data entry needs a non-empty name.');
            }

            if ($value !== null && ! is_scalar($value)) {
                throw NotificationRefused::validation('data', 'A data entry must be a string, a number, a boolean or null.');
            }

            $clean[$name] = $value;
        }

        $encoded = self::encodable($clean, 'data');

        if (mb_strlen($encoded) > self::DATA_MAX_CHARACTERS) {
            throw NotificationRefused::validation('data', 'The data may hold at most '.self::DATA_MAX_CHARACTERS.' characters once serialised.');
        }

        return $clean;
    }

    /**
     * A path starting with exactly one `/`, or an absolute `https://` URL, at
     * most 500 characters, with no control character and no backslash. Every
     * other scheme, a protocol-relative `//host` and `http:` are refused
     * (AC-85). An https URL also carries no whitespace and no user info.
     *
     * @throws NotificationRefused action_url_invalid
     */
    private static function actionUrl(string $url): string
    {
        $valid = $url !== ''
            && preg_match('//u', $url) === 1
            && mb_strlen($url) <= Limits::ACTION_URL
            && preg_match('/[\p{Cc}\\\\]/u', $url) !== 1
            && (
                (str_starts_with($url, '/') && ! str_starts_with($url, '//'))
                || (str_starts_with($url, 'https://') && VariableRules::accept(VariableType::Url, Limits::ACTION_URL, $url) !== null)
            );

        if (! $valid) {
            throw NotificationRefused::because(
                NotificationRefusal::ActionUrlInvalid,
                'The action URL must be a path starting with one "/" or an https URL, at most '.Limits::ACTION_URL.' characters.',
                'action_url',
            );
        }

        return $url;
    }

    /**
     * JSON-encode a value, so a request the payload hash could not encode
     * (invalid UTF-8, a non-finite number, a runaway depth) is refused here,
     * by name, instead of failing deep in the pipeline.
     *
     * @throws NotificationRefused
     */
    private static function encodable(mixed $value, string $field): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw NotificationRefused::validation($field, "The {$field} cannot be serialised: invalid text, or a number that is not finite.");
        }
    }
}
