<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

use InvalidArgumentException;
use LogicException;
use WeakMap;

/**
 * The decrypted credentials a driver is handed for one send (AC-6, AC-20).
 *
 * **No dump, log context or serialisation can carry a value, because the
 * object holds none.** The values live in a static {@see WeakMap} keyed by
 * the instance, so the instance has no property to dump: `var_export`,
 * `print_r`, `var_dump` and the `(array)` cast see an empty object (a
 * closure was tried first and rejected: PHP shows a closure's captured
 * variables in its debug output), `json_encode` sees no public property, and
 * `serialize` goes through {@see self::__serialize()}, which returns names
 * only. `__debugInfo()` shows names. A value comes out through
 * {@see self::get()}, by name, and nowhere else. The entry is freed with the
 * instance. The object cannot be cloned or unserialised.
 *
 * The one thing this cannot stop is a driver that reads a value and then
 * logs it: that is the driver's own code, and the redaction of a stored
 * error message (AC-10) is the second line of defence.
 */
final class DriverCredentials
{
    /** @var WeakMap<self, array<string, string>>|null */
    private static ?WeakMap $held = null;

    /**
     * @param  array<array-key, mixed>  $values  credential name to its plaintext value
     */
    public function __construct(array $values)
    {
        $held = [];

        foreach ($values as $name => $value) {
            if (! is_string($name) || $name === '') {
                throw new InvalidArgumentException('Credential names must be non-empty strings.');
            }

            if (! is_string($value)) {
                throw new InvalidArgumentException("The credential [{$name}] must be a string.");
            }

            $held[$name] = $value;
        }

        self::$held ??= new WeakMap;
        self::$held[$this] = $held;
    }

    /**
     * The value stored under a name, or null when there is none.
     */
    public function get(string $name): ?string
    {
        return $this->values()[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values());
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->values());
    }

    /**
     * What a dump shows: the names, never a value.
     *
     * @return array{fields: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['fields' => $this->names()];
    }

    /**
     * What `serialize()` writes: the names, never a value.
     *
     * @return array{fields: list<string>}
     */
    public function __serialize(): array
    {
        return ['fields' => $this->names()];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('DriverCredentials cannot be unserialised.');
    }

    private function __clone() {}

    /**
     * @return array<string, string>
     */
    private function values(): array
    {
        return self::$held[$this] ?? [];
    }
}
