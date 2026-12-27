<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

/**
 * The one projection of a template (T-040 plan step 12, AC-37, AC-103).
 *
 * Every read, every list and every audit row goes through here, so a stored
 * row becomes something a caller sees in exactly one place. `variables` comes
 * back as the normalised map (`type`, `required` and `max_length` on every
 * entry), the same shape `TemplateInput` accepts back on an update.
 */
final class TemplateView
{
    /**
     * @return array{id: string, created_at: string, updated_at: string, key: string, channel: string, locale: string, subject: ?string, body: string, variables: array<string, mixed>, is_active: bool, plugin_name: ?string}
     */
    public static function from(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
            'key' => (string) $row->key,
            'channel' => (string) $row->channel,
            'locale' => (string) $row->locale,
            'subject' => $row->subject === null ? null : (string) $row->subject,
            'body' => (string) $row->body,
            'variables' => self::variables($row->variables),
            'is_active' => (bool) $row->is_active,
            'plugin_name' => $row->plugin_name === null ? null : (string) $row->plugin_name,
        ];
    }

    /**
     * The stored variables as the typed map `TemplateInput::update` takes.
     *
     * @return array<string, array{type: string, required: bool, max_length: int}>
     */
    public static function variables(mixed $stored): array
    {
        $decoded = json_decode((string) $stored, true);

        if (! is_array($decoded)) {
            return [];
        }

        $variables = [];

        foreach ($decoded as $name => $declaration) {
            if (! is_array($declaration)) {
                continue;
            }

            $variables[(string) $name] = [
                'type' => (string) ($declaration['type'] ?? 'string'),
                'required' => (bool) ($declaration['required'] ?? true),
                'max_length' => (int) ($declaration['max_length'] ?? TemplateInput::VARIABLE_MAX_LENGTH_DEFAULT),
            ];
        }

        return $variables;
    }
}
