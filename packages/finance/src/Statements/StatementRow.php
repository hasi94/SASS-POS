<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

/**
 * One row or subtotal header of a profit and loss or a balance sheet (T-049
 * AC-13, AC-36, AC-38, AC-42): the account's own keys, then its figure keys
 * (`current`, and `comparison` and `change` when a comparison was asked; or
 * `balance`).
 */
final readonly class StatementRow
{
    /**
     * @param  array<string, string>  $figures
     */
    public function __construct(
        public string $accountId,
        public string $code,
        public string $name,
        public string $type,
        public ?string $subtype,
        public ?string $parentId,
        public int $depth,
        public bool $isPostable,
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
            $account->parentId,
            $account->depth,
            $account->isPostable,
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
            'parent_id' => $this->parentId,
            'depth' => $this->depth,
            'is_postable' => $this->isPostable,
            'is_active' => $this->isActive,
            'deleted' => $this->deleted,
            ...$this->figures,
        ];
    }
}
