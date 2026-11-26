<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use ReflectionNamedType;

/*
|--------------------------------------------------------------------------
| T-040 AC-105, kept true by T-040b step 27 - no route sends
|--------------------------------------------------------------------------
|
| T-040b mounts 22 routes under api/v1/notifications, which made T-040's "no
| route at all" test false by design (it is deleted, in this same change). What
| it protected survives as a narrower promise: a notification is requested
| through the published sender contract by the module that has something to
| say, never over HTTP. So no registered route's controller imports or resolves
| the sender (or the classes behind it), and no route path or name says send.
|
| Checked against the live route table and the controllers' own source and
| constructor types, so a route mounted from anywhere is found.
*/

/** Words (last segment of a class name) that put a controller on the send path. */
const QA_NOSEND_CLASSES = ['NotificationSender', 'DatabaseNotificationSender', 'RequestNotificationHandler', 'RequestNotification'];

/**
 * What puts one controller class on the send path: the source names one of the
 * send classes (comments stripped), or a constructor or invoke parameter is
 * typed as one, or as anything implementing the sender contract.
 *
 * @param  class-string  $class
 * @return list<string>
 */
function qaNoSendClassOffences(string $class): array
{
    $reflection = new ReflectionClass($class);
    $found = [];

    $file = $reflection->getFileName();
    $source = $file === false ? '' : SourceRules::codeOnly((string) file_get_contents($file));

    foreach (QA_NOSEND_CLASSES as $word) {
        if (preg_match('/\b'.$word.'\b/', $source) === 1) {
            $found[] = $class.' names '.$word;
        }
    }

    foreach (['__construct', '__invoke'] as $method) {
        if (! $reflection->hasMethod($method)) {
            continue;
        }

        foreach ($reflection->getMethod($method)->getParameters() as $parameter) {
            $type = $parameter->getType();

            if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $name = $type->getName();

            if (in_array(substr((string) strrchr('\\'.$name, '\\'), 1), QA_NOSEND_CLASSES, true)
                || (class_exists($name) || interface_exists($name)) && is_a($name, 'Flexipos\Contracts\Notifications\NotificationSender', true)) {
                $found[] = $class.'::'.$method.' takes '.$name;
            }
        }
    }

    return $found;
}

/**
 * @return list<string> every route that is on the send path, by controller, path or name
 */
function qaNoSendRouteOffenders(): array
{
    $found = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $uri = strtolower($route->uri());
        $name = strtolower((string) $route->getName());

        if (preg_match('/send/', $uri) === 1 || preg_match('/send/', $name) === 1) {
            $found[] = $route->uri().' has send in its path or name';
        }

        $controller = $route->getControllerClass();

        if ($controller !== null && class_exists($controller)) {
            foreach (qaNoSendClassOffences($controller) as $offence) {
                $found[] = $route->uri().': '.$offence;
            }
        }
    }

    return array_values(array_unique($found));
}

it('AC-105: no registered route reaches the sender, and none has send in its path or name', function () {
    expect(qaNoSendRouteOffenders())->toBe([]);
});

it('is not vacuous: the 22 notification routes are registered and each has a controller class that was read', function () {
    $routes = array_filter(
        Route::getRoutes()->getRoutes(),
        static fn ($route): bool => str_starts_with($route->uri(), 'api/v1/notifications/'),
    );

    expect($routes)->toHaveCount(22);

    foreach ($routes as $route) {
        $controller = $route->getControllerClass();

        expect($controller)->not->toBeNull()
            ->and(str_starts_with((string) $controller, 'App\Http\Controllers\Notifications\\'))->toBeTrue()
            ->and(class_exists((string) $controller))->toBeTrue();
    }
});

it('control: a controller importing the sender contract is reported', function () {
    $class = qaNoSendPlant('use Flexipos\Contracts\Notifications\NotificationSender;', 'private readonly NotificationSender $sender');

    Route::middleware('api')->get('api/v1/qa-plant/ok', $class);

    expect(qaNoSendRouteOffenders())->not->toBe([]);
});

it('control: a controller that only names the sender in a comment is not reported', function () {
    $class = qaNoSendPlant('// the NotificationSender is not used here', 'private readonly int $nothing');

    Route::middleware('api')->get('api/v1/qa-plant/comment', $class);

    expect(qaNoSendRouteOffenders())->toBe([]);
});

it('control: a route with send in its path is reported, and so is one with send in its name', function () {
    Route::middleware('api')->get('api/v1/qa-plant/send-now', fn () => response()->json([]));

    expect(qaNoSendRouteOffenders())->not->toBe([]);
});

it('control: a route with send in its name only is reported', function () {
    Route::middleware('api')->get('api/v1/qa-plant/other', fn () => response()->json([]))->name('qa.plant.send');

    expect(qaNoSendRouteOffenders())->not->toBe([]);
});

/**
 * A planted invokable controller class in a temporary file, required once.
 *
 * @return class-string
 */
function qaNoSendPlant(string $import, string $constructorParameter): string
{
    $name = 'QaNoSendPlant'.bin2hex(random_bytes(5));
    $dir = sys_get_temp_dir().'/qa_nosend_'.bin2hex(random_bytes(6));
    $path = $dir.'/'.$name.'.php';

    File::ensureDirectoryExists($dir);

    file_put_contents($path, "<?php\n\nnamespace Tests\\Feature\\Planted;\n\n{$import}\n\nfinal class {$name}\n{\n    public function __construct({$constructorParameter}) {}\n\n    public function __invoke(): void {}\n}\n");

    require_once $path;

    // Plain functions, not the facade: a shutdown function runs after the application is gone.
    register_shutdown_function(static function () use ($path, $dir): void {
        @unlink($path);
        @rmdir($dir);
    });

    /** @var class-string $class */
    $class = 'Tests\\Feature\\Planted\\'.$name;

    return $class;
}
