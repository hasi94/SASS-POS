<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\UpdateExpenseCategory;

/**
 * Change the name or the account of an expense category (T-046 AC-6).
 *
 * `categoryId` is the raw id from the request and is judged first (a malformed
 * one is `validation` naming `category_id`, D-33). `body` is the decoded
 * request: only `name` and `account_id` may be named; a body naming `code` or
 * `is_active`, or any other key, is refused.
 */
final class UpdateExpenseCategory
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly mixed $categoryId,
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
