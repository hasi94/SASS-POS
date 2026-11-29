<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Finance;

use RuntimeException;

/**
 * {@see FinancialAccounts} refused a lookup or a use (T-042 AC-1, AC-2).
 *
 * Not constructible without a cause: the constructor is private and every way
 * in is a named constructor carrying one {@see FinancialAccountRefusal}.
 * `field` names the request field being validated when there is one, so a
 * caller can attach the refusal to its input.
 */
final class FinancialAccountRefused extends RuntimeException
{
    private function __construct(
        public readonly FinancialAccountRefusal $reason,
        public readonly ?string $field,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $message, ?string $field = null): self
    {
        return new self(FinancialAccountRefusal::FinancialAccountNotFound, $field, $message);
    }

    public static function notLive(string $message, ?string $field = null): self
    {
        return new self(FinancialAccountRefusal::FinancialAccountNotLive, $field, $message);
    }

    public static function inactive(string $message, ?string $field = null): self
    {
        return new self(FinancialAccountRefusal::FinancialAccountInactive, $field, $message);
    }

    public static function invalidDate(string $message, ?string $field = null): self
    {
        return new self(FinancialAccountRefusal::InvalidDate, $field, $message);
    }
}
