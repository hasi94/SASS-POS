<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Organization;

/**
 * Implemented by a module's service provider to declare the settings that
 * module owns (T-041 plan Ruling 6, D-42).
 *
 * The permission registry's shape (`DeclaresPermissions`): declaration is how
 * a key becomes known, and the registry's domain is the set of booted
 * providers implementing this. Lives in `packages/contracts` because a module
 * implementing it must not depend on `packages/organization` to do so.
 */
interface DeclaresSettings
{
    /**
     * Every setting this provider owns.
     *
     * @return list<SettingDeclaration>
     */
    public function settingDeclarations(): array;
}
