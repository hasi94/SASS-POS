<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Rendering\VariableType;
use Flexipos\Notifications\Support\Fields;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\Limits;

/**
 * Pure parsing of a template create or update body (T-040 plan step 6;
 * AC-26 to AC-35, AC-118).
 *
 * No database and no container. The first rule that fails throws, naming the
 * field, and nothing is trimmed, truncated or coerced: the body that is
 * stored is the body that was submitted, byte for byte (AC-31).
 */
final class TemplateInput
{
    /** @var list<string> */
    public const CREATE_FIELDS = ['key', 'channel', 'locale', 'subject', 'body', 'variables', 'is_active'];

    /** @var list<string> */
    public const UPDATE_FIELDS = ['subject', 'body', 'variables'];

    public const BODY_MAX = 20000;

    /** The limit of a message that travels as a text message (AC-31, AC-48). */
    public const SHORT_BODY_MAX = 1600;

    public const VARIABLES_MAX = 30;

    public const VARIABLE_MAX_LENGTH_FLOOR = 1;

    public const VARIABLE_MAX_LENGTH_CEILING = 1000;

    public const VARIABLE_MAX_LENGTH_DEFAULT = 200;

    private const KEY = '/\A[a-z][a-z0-9_.]{0,'.(Limits::TEMPLATE_KEY - 1).'}\z/';

    private const LOCALE = '/\A[a-z]{2}(-[A-Z]{2})?\z/';

    /** Channels whose template carries a subject (the e-mail subject, the in-app title). */
    private const SUBJECT_CHANNELS = [Channel::Email, Channel::InApp];

    /** Channels whose rendered text is capped at {@see self::SHORT_BODY_MAX}. */
    private const SHORT_CHANNELS = [Channel::Sms, Channel::Whatsapp];

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws NotificationRefused
     */
    public static function create(array $body): TemplateDraft
    {
        Fields::only($body, self::CREATE_FIELDS);

        $key = self::key($body['key'] ?? null);

        $channel = Input::enum($body['channel'] ?? null, Channel::class, 'channel');

        if (! $channel->isSendable()) {
            throw NotificationRefused::because(NotificationRefusal::ChannelNotSupported, 'The channel is not supported yet.', 'channel');
        }

        return new TemplateDraft(
            $key,
            $channel,
            self::locale($body['locale'] ?? null),
            array_key_exists('is_active', $body) ? Input::flag($body['is_active'], 'is_active') : true,
            self::content($channel, $body['subject'] ?? null, $body['body'] ?? null, $body['variables'] ?? null),
        );
    }

    /**
     * A template key: lower case, starting with a letter, letters, digits,
     * `_` and `.`, at most 80 characters. Also what a send request's
     * `template_key` must look like, so a key refused on a create is refused
     * there too. `$field` is the name the refusal reports.
     *
     * @throws NotificationRefused
     */
    public static function key(mixed $value, string $field = 'key'): string
    {
        if (! is_string($value) || preg_match(self::KEY, $value) !== 1) {
            throw NotificationRefused::validation($field, 'The key must be lower case, start with a letter and use only letters, digits, "_" and ".", at most '.Limits::TEMPLATE_KEY.' characters.');
        }

        return $value;
    }

    /**
     * A locale: `en` or `en-GB`, exactly (AC-28). Also the strict parser the
     * template list filter uses, so a value refused on a create is refused
     * there too.
     *
     * @throws NotificationRefused
     */
    public static function locale(mixed $value): string
    {
        if (! is_string($value) || preg_match(self::LOCALE, $value) !== 1) {
            throw NotificationRefused::validation('locale', 'The locale must look like "en" or "en-GB".');
        }

        return $value;
    }

    /**
     * Parse an update against the stored template.
     *
     * Only `subject`, `body` and `variables` may change; every other key,
     * unknown ones included, is refused `not_updatable_here` and named
     * together (AC-35). The supplied values replace the stored ones whole,
     * and the result is validated as a whole, so a new body cannot use a
     * variable the stored map does not declare, and a new map cannot drop one
     * the stored text still uses.
     *
     * @param  array<array-key, mixed>  $body
     * @param  array<string, array{type: string, required: bool, max_length: int}>  $storedVariables
     *
     * @throws NotificationRefused
     */
    public static function update(array $body, Channel $channel, ?string $storedSubject, string $storedBody, array $storedVariables): TemplateContent
    {
        if ($body === []) {
            throw NotificationRefused::because(NotificationRefusal::Validation, 'The update names no field.');
        }

        Fields::only($body, self::UPDATE_FIELDS, NotificationRefusal::NotUpdatableHere);

        return self::content(
            $channel,
            array_key_exists('subject', $body) ? $body['subject'] : $storedSubject,
            array_key_exists('body', $body) ? $body['body'] : $storedBody,
            array_key_exists('variables', $body) ? $body['variables'] : $storedVariables,
        );
    }

    /**
     * @throws NotificationRefused
     */
    private static function content(Channel $channel, mixed $subject, mixed $body, mixed $variables): TemplateContent
    {
        if (in_array($channel, self::SUBJECT_CHANNELS, true)) {
            $subject = Input::string($subject, 1, Limits::SUBJECT, 'subject');
        } elseif ($subject !== null) {
            throw NotificationRefused::because(NotificationRefusal::SubjectNotSupported, 'This channel has no subject.', 'subject');
        }

        $text = self::text($body, in_array($channel, self::SHORT_CHANNELS, true) ? self::SHORT_BODY_MAX : self::BODY_MAX);
        $declared = self::variables($variables);

        $names = [];

        foreach ([['subject', $subject], ['body', $text]] as [$field, $source]) {
            if ($source === null) {
                continue;
            }

            foreach (TemplateSyntax::names(TemplateSyntax::parse($source, $field)) as $name) {
                if (! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        $undeclared = array_values(array_filter($names, static fn (string $name): bool => ! array_key_exists($name, $declared)));

        if ($undeclared !== []) {
            throw NotificationRefused::because(
                NotificationRefusal::UndeclaredVariable,
                'These placeholders are not declared in the variables: '.implode(', ', $undeclared).'.',
                'variables',
                ['names' => $undeclared],
            );
        }

        return new TemplateContent($subject, $text, $declared, $names);
    }

    /**
     * A body: valid UTF-8, no NUL, 1 to `$max` characters and not blank once
     * trimmed. Tabs and line breaks are allowed, and the value comes back
     * untouched.
     *
     * @throws NotificationRefused
     */
    private static function text(mixed $value, int $max): string
    {
        if (! is_string($value)) {
            throw NotificationRefused::validation('body', 'The body must be a string.');
        }

        if (preg_match('//u', $value) !== 1) {
            throw NotificationRefused::validation('body', 'The body is not valid UTF-8.');
        }

        if (str_contains($value, "\0")) {
            throw NotificationRefused::validation('body', 'The body contains a NUL byte.');
        }

        $length = mb_strlen($value);

        if ($length < 1 || $length > $max) {
            throw NotificationRefused::validation('body', "The body must be 1 to {$max} characters.");
        }

        if (preg_replace('/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $value) === '') {
            throw NotificationRefused::validation('body', 'The body must not be blank.');
        }

        return $value;
    }

    /**
     * @return array<string, array{type: string, required: bool, max_length: int}>
     *
     * @throws NotificationRefused
     */
    private static function variables(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw NotificationRefused::validation('variables', 'The variables must be an object of declarations.');
        }

        if (count($value) > self::VARIABLES_MAX) {
            throw NotificationRefused::validation('variables', 'At most '.self::VARIABLES_MAX.' variables may be declared.');
        }

        $declared = [];

        foreach ($value as $name => $entry) {
            if (! is_string($name) || ! TemplateSyntax::isName($name)) {
                throw NotificationRefused::validation('variables', 'A variable name must be 1 to 40 lower-case letters, digits or "_", starting with a letter.');
            }

            if (! is_array($entry) || array_is_list($entry)) {
                throw NotificationRefused::validation('variables', "The declaration of [{$name}] must be an object.");
            }

            $unknown = array_values(array_diff(array_map('strval', array_keys($entry)), ['type', 'required', 'max_length']));

            if ($unknown !== []) {
                throw NotificationRefused::validation('variables', "The declaration of [{$name}] has unknown keys: ".implode(', ', $unknown).'.');
            }

            $type = is_string($entry['type'] ?? null) ? VariableType::tryFrom($entry['type']) : null;

            if ($type === null) {
                throw NotificationRefused::validation('variables', "The type of [{$name}] must be one of string, number, date, url.");
            }

            $declared[$name] = [
                'type' => $type->value,
                'required' => array_key_exists('required', $entry) ? Input::flag($entry['required'], 'variables') : true,
                'max_length' => array_key_exists('max_length', $entry)
                    ? Input::integer($entry['max_length'], self::VARIABLE_MAX_LENGTH_FLOOR, self::VARIABLE_MAX_LENGTH_CEILING, 'variables')
                    : self::VARIABLE_MAX_LENGTH_DEFAULT,
            ];
        }

        return $declared;
    }
}
