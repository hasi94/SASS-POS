<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Flexipos\Payroll\PayrollServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| T-048 step A1 - the package is wired into the host (AC-5, AC-90)
|--------------------------------------------------------------------------
*/

it('loads the payroll provider', function () {
    expect(app()->getLoadedProviders())->toHaveKey(PayrollServiceProvider::class);
});

it('declares no route, command or scheduled job of its own (AC-5, AC-90)', function () {
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $uses = $route->getAction('uses');
        $controller = $route->getAction('controller');
        $routes[] = (is_string($uses) ? $uses : 'closure').'|'.(is_string($controller) ? $controller : '');
    }

    $commands = array_map(static fn ($command): string => $command::class, array_values(Artisan::all()));

    $scheduled = array_map(
        static fn ($event): string => (string) ($event->command ?? '').'|'.(string) $event->description,
        app(Schedule::class)->events(),
    );

    // Printed so an empty sweep reads as empty and not as clean.
    fwrite(STDOUT, sprintf("\nroutes examined: %d, commands examined: %d, scheduled events examined: %d\n", count($routes), count($commands), count($scheduled)));

    expect($routes)->not->toBe([])
        ->and($commands)->not->toBe([]);

    foreach ([...$routes, ...$commands, ...$scheduled] as $entry) {
        expect(str_contains($entry, 'Flexipos\\Payroll'))->toBeFalse();
    }
});
