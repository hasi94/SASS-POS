<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;

/**
 * The five figures of one balance, derived from a triple's ledger entries and
 * from nothing else (T-044 plan Ruling 8, AC-20, D-6, D-7).
 *
 * Pure, in whole half days. For one employee, leave type and year:
 *
 * | Figure | Is |
 * |---|---|
 * | `entitled` | the sum of `entitlement` entries |
 * | `adjusted` | the sum of `adjustment` entries |
 * | `taken` | minus the sum of `take` and `restore` entries |
 * | `pending` | minus the sum of `hold` and `release` entries |
 * | `available` | the sum of every entry |
 *
 * so `available = entitled + adjusted - taken - pending` holds **by
 * construction**, and a test asserts it on every dataset row. This is what a
 * decision reads (never the stored row) and what the stored row is rewritten
 * from.
 */
final readonly class BalanceFigures
{
    public function __construct(
        public LeaveDays $entitled,
        public LeaveDays $adjusted,
        public LeaveDays $taken,
        public LeaveDays $pending,
        public LeaveDays $available,
    ) {}

    /**
     * @param  list<array{kind: LedgerKind, halves: int}>  $entries  one per ledger entry of the triple, in any order
     */
    public static function fromEntries(array $entries): self
    {
        $entitled = 0;
        $adjusted = 0;
        $takenSum = 0;
        $holdSum = 0;
        $available = 0;

        foreach ($entries as $entry) {
            $halves = $entry['halves'];
            $available += $halves;

            switch ($entry['kind']) {
                case LedgerKind::Entitlement:
                    $entitled += $halves;
                    break;
                case LedgerKind::Adjustment:
                    $adjusted += $halves;
                    break;
                case LedgerKind::Take:
                case LedgerKind::Restore:
                    $takenSum += $halves;
                    break;
                case LedgerKind::Hold:
                case LedgerKind::Release:
                    $holdSum += $halves;
                    break;
            }
        }

        return new self(
            LeaveDays::ofHalves($entitled),
            LeaveDays::ofHalves($adjusted),
            LeaveDays::ofHalves(-$takenSum),
            LeaveDays::ofHalves(-$holdSum),
            LeaveDays::ofHalves($available),
        );
    }

    /** The figures of a triple with no entry: all zero. */
    public static function none(): self
    {
        return self::fromEntries([]);
    }

    /**
     * The five `leave_balances` columns, in the stored four-decimal form.
     *
     * @return array<string, string>
     */
    public function toColumns(): array
    {
        return [
            'entitled' => $this->entitled->toStored(),
            'adjusted' => $this->adjusted->toStored(),
            'taken' => $this->taken->toStored(),
            'pending' => $this->pending->toStored(),
            'available' => $this->available->toStored(),
        ];
    }

    public function equals(self $other): bool
    {
        return $this->toColumns() === $other->toColumns();
    }
}
