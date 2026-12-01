<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * An expense category as every category slice returns it (T-046 plan Ruling 14;
 * AC-1, AC-10).
 *
 * A soft-deleted category is returned with its deletion mark; the flag is a
 * boolean whatever the engine hands back (the stand-in returns an integer).
 */
final readonly class ExpenseCategoryView
{
    public function __construct(
        public string $categoryId,
        public string $code,
        public string $name,
        public string $accountId,
        public bool $isActive,
        public ?string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public ?string $deletedAt,
    ) {}

    /**
     * A row of `expense_categories`.
     */
    public static function fromRow(object $row): self
    {
        return new self(
            (string) $row->id,
            (string) $row->code,
            (string) $row->name,
            (string) $row->account_id,
            (bool) $row->is_active,
            $row->created_by === null ? null : (string) $row->created_by,
            (string) $row->created_at,
            (string) $row->updated_at,
            $row->deleted_at === null ? null : (string) $row->deleted_at,
        );
    }

    /**
     * @return array<string, string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'category_id' => $this->categoryId,
            'code' => $this->code,
            'name' => $this->name,
            'account_id' => $this->accountId,
            'is_active' => $this->isActive,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'deleted_at' => $this->deletedAt,
        ];
    }
}
