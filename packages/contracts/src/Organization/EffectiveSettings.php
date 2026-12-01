<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Organization;

/**
 * The effective value of settings at a branch and terminal, for a package that
 * may not query the settings tables (T-041 plan Ruling 2, D-42, AC-13).
 *
 * The hierarchy is organization's: terminal, then branch, then company, then
 * the registry default. Implemented over the one resolver that already answers
 * it, so there is no second copy of the order.
 *
 * Implemented by `packages/organization`.
 */
interface EffectiveSettings
{
    /**
     * The effective, decoded value of each registered, non-secret key among
     * `$keys`, keyed by the key.
     *
     * A key with no registry row is **omitted**, so a caller falls back to its
     * own declared default (D-42); a secret key is omitted too, because a
     * published read must never carry one. The value is decoded JSON: an
     * integer is an `int`, a number an `int` or `float`, a string a `string`.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function valuesAt(array $keys, ?string $branchId, ?string $terminalId): array;
}
