<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * A category update request after every pure check (T-046 AC-6).
 *
 * `values` holds exactly the fields the body named, keyed by field name and in
 * the order they are checked in: `name` and `account_id` only, each already normalised (the
 * name trimmed, the account id folded to upper case). A category's request
 * fields and stored columns share their names, so the same map is what the
 * writer's allow-list is written in.
 */
final readonly class CategoryChanges
{
    /**
     * @param  array<string, string>  $values
     */
    public function __construct(public array $values) {}

    /**
     * Whether the body names the account, the change the expense count guards.
     */
    public function namesAccount(): bool
    {
        return array_key_exists('account_id', $this->values);
    }
}
