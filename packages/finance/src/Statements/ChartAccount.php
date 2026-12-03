<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Flexipos\Contracts\Finance\AccountSubtype;
use Flexipos\Contracts\Finance\AccountType;

/**
 * One account of the chart as the statements place it: a typed copy of the
 * stored row, so nothing downstream touches a database row (T-049 AC-56).
 *
 * The subtype is kept as the stored string and is only ever compared with
 * `cogs`: the type decides every sign and every section but the one split of
 * the expenses (D-12).
 */
final readonly class ChartAccount
{
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $code,
        public string $name,
        public AccountType $type,
        public ?string $subtype,
        public int $depth,
        public bool $isPostable,
        public bool $isActive,
        public bool $deleted,
    ) {}

    public static function fromRow(object $row): self
    {
        /** @var object{id: string, parent_id: ?string, code: string, name: string, type: string, subtype: ?string, depth: int|string, is_postable: int|bool, is_active: int|bool, deleted_at: ?string} $row */
        return new self(
            (string) $row->id,
            $row->parent_id === null ? null : (string) $row->parent_id,
            (string) $row->code,
            (string) $row->name,
            AccountType::from((string) $row->type),
            $row->subtype === null ? null : (string) $row->subtype,
            (int) $row->depth,
            (bool) $row->is_postable,
            (bool) $row->is_active,
            $row->deleted_at !== null,
        );
    }

    public function isCostOfSales(): bool
    {
        return $this->type === AccountType::Expense && $this->subtype === AccountSubtype::Cogs->value;
    }
}
