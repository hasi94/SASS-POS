<?php

declare(strict_types=1);

namespace Flexipos\Organization\Tests\Support;

/**
 * A second, distinct provider class, so a test can have two providers
 * declaring the same key two ways (Laravel keys providers by class name).
 */
final class SecondFixtureSettingsProvider extends FixtureSettingsProvider {}
