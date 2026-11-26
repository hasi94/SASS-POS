<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| T-040 AC-105 - no HTTP surface for the notifications package
|--------------------------------------------------------------------------
|
| Part 1 ships handlers and console commands only: the package has no
| routes directory, and no registered route resolves to one of its classes
| or to a controller under the notifications controller namespace. Checked
| against the live route table, so a route mounted from anywhere is found.
|
| This file lives until T-040b step 27, which deletes it and replaces it
| with a rule that no route reaches the sender.
*/

/**
 * @return list<string>
 */
function qaNotificationsHttpOffenders(): array
{
    $found = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $action = ltrim((string) $route->getActionName(), '\\');
        $uri = strtolower($route->uri());

        $byAction = str_starts_with($action, 'Flexipos\\Notifications\\')
            || str_starts_with($action, 'App\\Http\\Controllers\\Notifications\\');
        $byUri = preg_match('#(?:\A|/)(?:notifications?|notification-(?:templates|consents)|channel-configs|deliveries)(?:/|\z)#', $uri) === 1;

        if ($byAction || $byUri) {
            $found[] = $route->uri().' -> '.$action;
        }
    }

    return $found;
}

function qaNotificationsHasRoutesDirectory(string $package): bool
{
    return is_dir($package.'/routes');
}

it('AC-105: the package has no routes directory', function () {
    $package = dirname(__DIR__, 4).'/packages/notifications';

    expect(is_dir($package))->toBeTrue()
        ->and(qaNotificationsHasRoutesDirectory($package))->toBeFalse();
});

it('AC-105: no registered route belongs to the package, by action or by path', function () {
    expect(qaNotificationsHttpOffenders())->toBe([]);
});

it('control: a route to a package class is reported', function () {
    Route::middleware('api')->get('api/v1/anything', 'Flexipos\Notifications\Plant@index');

    expect(qaNotificationsHttpOffenders())->not->toBe([]);
});

it('control: a route to a controller under the notifications namespace is reported', function () {
    Route::middleware('api')->get('api/v1/anything', 'App\Http\Controllers\Notifications\PlantController@index');

    expect(qaNotificationsHttpOffenders())->not->toBe([]);
});

it('control: a closure route on a notification path is reported', function () {
    Route::middleware('api')->get('api/v1/notifications', fn () => response()->json([]));

    expect(qaNotificationsHttpOffenders())->toContain('api/v1/notifications -> Closure');
});

it('control: a routes directory inside a package is detectable', function () {
    $package = sys_get_temp_dir().'/qa_notifications_pkg_'.bin2hex(random_bytes(6));

    try {
        File::ensureDirectoryExists($package.'/routes');

        expect(qaNotificationsHasRoutesDirectory($package))->toBeTrue();
    } finally {
        File::deleteDirectory($package);
    }
});
