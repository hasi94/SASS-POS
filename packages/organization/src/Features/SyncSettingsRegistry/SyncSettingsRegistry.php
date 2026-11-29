<?php

declare(strict_types=1);

namespace Flexipos\Organization\Features\SyncSettingsRegistry;

/**
 * One request to reconcile the tenant's `settings_registry` with what the
 * booted providers declare (T-041 plan Ruling 6, D-42).
 *
 * **It carries nothing, and the emptiness is the design**, as the permission
 * sync's command does: a field naming which keys to sync would make the result
 * depend on the caller rather than on the declarations, and "the registry holds
 * what the application declares" would stop being checkable.
 */
final class SyncSettingsRegistry {}
