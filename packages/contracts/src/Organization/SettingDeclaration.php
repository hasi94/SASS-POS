<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Organization;

use InvalidArgumentException;

/**
 * One setting as the module that owns it declares it (T-041 plan Rulings 2 and
 * 6, D-42, AC-12).
 *
 * The same shape as a `settings_registry` row: a key, the owning module, a
 * type from the closed vocabulary organization's rules understand, a default,
 * the validation rules in that vocabulary (`min`, `max`, `max_length`, `in`)
 * and whether the key syncs to the till. Validating at construction means a
 * malformed declaration cannot exist as a value. Whether the default passes
 * its own rules is the registry sync's check, because the rules live in
 * organization.
 *
 * Declaring a key is how it becomes registered; nothing else writes
 * `settings_registry`.
 */
final readonly class SettingDeclaration
{
    /** `settings_registry.key` is VARCHAR(120). */
    public const MAX_KEY_LENGTH = 120;

    /** The setting types the validation vocabulary closes over. */
    public const TYPES = ['string', 'integer', 'number', 'boolean', 'json'];

    /**
     * @param  array<string, mixed>  $validation  rules in the registry's vocabulary; empty means none
     */
    public function __construct(
        public string $key,
        public string $module,
        public string $type,
        public mixed $default,
        public array $validation,
        public bool $syncToPos,
    ) {
        if ($key === '' || trim($key) !== $key || strlen($key) > self::MAX_KEY_LENGTH) {
            throw new InvalidArgumentException('A setting declaration needs a key of 1 to '.self::MAX_KEY_LENGTH.' characters.');
        }

        if ($module === '' || trim($module) !== $module) {
            throw new InvalidArgumentException("Setting [{$key}] declares no module.");
        }

        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Setting [{$key}] declares a type outside the vocabulary.");
        }
    }
}
