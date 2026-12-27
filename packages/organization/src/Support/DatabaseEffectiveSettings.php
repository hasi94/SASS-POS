<?php

declare(strict_types=1);

namespace Flexipos\Organization\Support;

use Flexipos\Contracts\Organization\EffectiveSettings;

/**
 * {@see EffectiveSettings} over the tenant database (T-041 plan Ruling 2,
 * D-42, AC-13).
 *
 * A thin read over the one resolver that already knows the order, so there is
 * no second copy of terminal, branch, company, default. Nothing is cached and
 * nothing is memoised (T-014 Ruling 15): every call reads the connection the
 * process is entered into, so two tenants on one worker never see each other.
 *
 * A key with no registry row never reaches the answer (the resolver walks the
 * registry), so the caller applies its own default; a secret is reported by
 * the resolver as `is_set` with no `value`, and is omitted here.
 */
final class DatabaseEffectiveSettings implements EffectiveSettings
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function valuesAt(array $keys, ?string $branchId, ?string $terminalId): array
    {
        if ($keys === []) {
            return [];
        }

        $wanted = array_flip($keys);
        $values = [];

        foreach (SettingsResolver::effective($this->tenant->get(), $branchId, $terminalId) as $item) {
            $key = (string) $item['key'];

            if (isset($wanted[$key]) && array_key_exists('value', $item)) {
                $values[$key] = $item['value'];
            }
        }

        return $values;
    }
}
