<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Organization;

/**
 * Writes the settings the booted providers declare into the tenant's
 * `settings_registry` (T-041 plan Rulings 2 and 6, D-42).
 *
 * **Idempotent and never destructive.** A missing key is inserted; a key the
 * same module owns whose definition differs is updated; nothing is deleted. A
 * key owned by another module, and a declaration whose default fails its own
 * rules, are refused and left alone. Implemented by `packages/organization`;
 * `seed_core` calls it after the permissions are seeded.
 */
interface SettingsRegistrySync
{
    /**
     * Run the sync over the tenant database the process is entered into.
     *
     * @return list<string> the keys that were refused, in the order met; empty when every declaration landed
     */
    public function sync(): array;
}
