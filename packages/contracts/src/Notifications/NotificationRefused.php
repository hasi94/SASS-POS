<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

use RuntimeException;

/**
 * The one exception every notifications slice and rule throws when it
 * refuses a request (the `FinanceRefused` shape).
 *
 * **Not constructible without a cause**: the constructor is private and the
 * only ways in are {@see self::because()} and {@see self::validation()}.
 * `field` names the offending request field when there is one; `context`
 * carries what a caller needs to act on the refusal (the id of the row that
 * holds a key, the offending keys of a body, every failing variable name).
 * The message is operator-facing and never echoes raw input, a credential or
 * a recipient address.
 */
final class NotificationRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    private function __construct(
        public readonly NotificationRefusal $reason,
        public readonly ?string $field,
        public readonly array $context,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function because(
        NotificationRefusal $reason,
        string $message,
        ?string $field = null,
        array $context = [],
    ): self {
        return new self($reason, $field, $context, $message);
    }

    /**
     * A malformed or missing field (the common case, `validation`).
     */
    public static function validation(string $field, string $message): self
    {
        return new self(NotificationRefusal::Validation, $field, [], $message);
    }
}
