<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

/**
 * One row of a trial balance (T-049 AC-18, AC-20): the account, then its
 * figures in the keys of the mode asked (`debit` and `credit`, or the six
 * period columns). Each mode's row keys are fixed and never mixed (AC-56).
 */
final readonly class TrialBalanceRow
{
    /**
     * @param  array<string, string>  $figures  four-decimal strings, in the order the mode fixes
     */
    public function __construct(
        public string $accountId,
        public string $code,
        public string $name,
        public string $type,
        public ?string $subtype,
        public bool $isActive,
        public bool $deleted,
        public array $figures,
    ) {}

    /**
     * @param  array<string, string>  $figures
     */
    public static function of(ChartAccount $account, array $figures): self
    {
        return new self(
            $account->id,
            $account->code,
            $account->name,
            $account->type->value,
            $account->subtype,
            $account->isActive,
            $account->deleted,
            $figures,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'account_id' => $this->accountId,
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type,
            'subtype' => $this->subtype,
            'is_active' => $this->isActive,
            'deleted' => $this->deleted,
            ...$this->figures,
        ];
    }
}
