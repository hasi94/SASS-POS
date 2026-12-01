<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Templates;

use Flexipos\Notifications\NotificationsServiceProvider;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use ReflectionClass;

/*
|--------------------------------------------------------------------------
| T-040 plan step 12 - AC-38: there is no delete operation for a template
|--------------------------------------------------------------------------
|
| Templates are deactivated, never deleted, because `deliveries.template_key`
| is a name and not a foreign key (D-13). The claim is a negative, so it is
| proved by reading what the package holds: no slice, no handler method, no
| audit action and no permission description speaks of removing a template.
*/

/**
 * Every class name under `src/Features`, from the directory tree.
 *
 * @return list<string>
 */
function notificationsFeatureNames(): array
{
    $names = [];

    foreach (glob(dirname(__DIR__, 2).'/src/Features/*', GLOB_ONLYDIR) ?: [] as $directory) {
        $names[] = basename($directory);

        foreach (glob($directory.'/*.php') ?: [] as $file) {
            $names[] = basename($file, '.php');
        }
    }

    return $names;
}

it('has no slice named for deleting, removing or purging a template (AC-38)', function () {
    $names = notificationsFeatureNames();

    expect($names)->not->toBe([])
        ->and($names)->toContain('CreateTemplate', 'DeactivateTemplate', 'DeleteChannelConfig');

    $offenders = array_values(array_filter(
        $names,
        static fn (string $name): bool => preg_match('/(Delete|Remove|Destroy|Purge|Drop)\w*Template|Template\w*(Delete|Remove|Destroy|Purge|Drop)/i', $name) === 1,
    ));

    expect($offenders)->toBe([]);
});

it('has no handler method, audit action or permission that deletes a template (AC-38)', function () {
    foreach (glob(dirname(__DIR__, 2).'/src/Features/*Template*/*Handler.php') ?: [] as $file) {
        $class = 'Flexipos\\Notifications\\Features\\'.basename(dirname($file)).'\\'.basename($file, '.php');
        $methods = array_map(static fn ($method): string => $method->getName(), (new ReflectionClass($class))->getMethods());

        expect(array_values(array_filter($methods, static fn (string $name): bool => preg_match('/delete|remove|destroy|purge/i', $name) === 1)))->toBe([], $class);
    }

    $templateActions = array_values(array_filter(NotificationsAuditActions::ALL, static fn (string $action): bool => str_contains($action, 'template')));

    expect($templateActions)->toBe([
        'notifications_template_created',
        'notifications_template_updated',
        'notifications_template_activated',
        'notifications_template_deactivated',
    ]);

    foreach ((new NotificationsServiceProvider(app()))->permissionDeclarations() as $declaration) {
        if ($declaration->group === 'templates') {
            expect($declaration->description)->not->toMatch('/delet|remov/i');
        }
    }

    expect(NotificationsPermissions::KEYS)->not->toContain('notifications.templates.delete');
});
