<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\LeaveDays;

/**
 * A validated leave type, as {@see TypeRules} produces it from a request
 * (T-044 AC-14 to AC-16).
 *
 * Every field is already in the form a `leave_types` row stores: the code
 * upper-cased, the name trimmed, the five flags real booleans, `counts_as` a
 * member of its closed set, `annual_entitlement` a whole number of half days
 * and `max_consecutive_days` null for "no limit".
 */
final readonly class TypeInput
{
    /**
     * The four fields that decide how a request is judged and what a balance
     * means, so they may change only while nothing references the type (AC-16).
     *
     * @var list<string>
     */
    public const LOCKED_WHILE_IN_USE = ['is_paid', 'requires_balance', 'counts_as', 'allows_half_day'];

    public function __construct(
        public string $code,
        public string $name,
        public bool $isPaid,
        public bool $requiresBalance,
        public CountsAs $countsAs,
        public bool $allowsHalfDay,
        public bool $allowsNegativeBalance,
        public LeaveDays $annualEntitlement,
        public ?int $maxConsecutiveDays,
    ) {}

    /**
     * The fields as an audit row or a diff names them, in one fixed order.
     *
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'is_paid' => $this->isPaid,
            'requires_balance' => $this->requiresBalance,
            'counts_as' => $this->countsAs->value,
            'allows_half_day' => $this->allowsHalfDay,
            'allows_negative_balance' => $this->allowsNegativeBalance,
            'annual_entitlement' => $this->annualEntitlement->toStored(),
            'max_consecutive_days' => $this->maxConsecutiveDays,
        ];
    }

    /**
     * The names of the fields that differ from another type, in the order of
     * {@see self::fields()}: empty for an update that changes nothing.
     *
     * @return list<string>
     */
    public function changedFrom(self $other): array
    {
        $mine = $this->fields();
        $theirs = $other->fields();
        $changed = [];

        foreach ($mine as $field => $value) {
            if ($value !== $theirs[$field]) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * The changed fields among those that are locked while the type is in use.
     *
     * @return list<string>
     */
    public function lockedFieldsChangedFrom(self $other): array
    {
        return array_values(array_intersect($this->changedFrom($other), self::LOCKED_WHILE_IN_USE));
    }
}
