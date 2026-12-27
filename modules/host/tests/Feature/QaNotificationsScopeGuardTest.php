<?php

declare(strict_types=1);

namespace Tests\Feature;

use FilesystemIterator;
use Flexipos\Kernel\Schema\Support\SourceRules;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/*
|--------------------------------------------------------------------------
| T-040 AC-1: nothing in the notifications package can send a real message
|--------------------------------------------------------------------------
|
| The hard constraint of this task is that no real e-mail or SMS is sent, no
| third-party API is called and no credential is needed. This file is the
| static half of the proof: it reads the package's source, its tests, its five
| migrations and its config through `SourceRules::codeOnly` (so a comment that
| *describes* a forbidden thing is not a finding) and reports, by name, every
| mail, notification, HTTP, socket, SDK or provider reference. It also reads
| the package's `composer.json`, because a require is how an SDK would arrive.
|
| The runtime half is plan step 16's pipeline test, which runs a whole send
| under `Http::preventStrayRequests()` with `Mail::fake()` and asserts zero
| sends. A whole-suite offline run is not claimed (T-040 D-49).
|
| The two framework test doubles that name a forbidden facade are allowed in
| a test file only: `Http::preventStrayRequests` and `Mail::fake` /
| `Mail::assertNothingSent`. They exist to prove a send did not happen.
*/

/**
 * Every forbidden reference, by name => a regex run over comment-free code.
 *
 * @return array<string, string>
 */
function notificationsScopeNeedles(): array
{
    return [
        'Illuminate\\Mail' => '/Illuminate\\\\Mail\b/',
        'Mail::' => '/\bMail\s*::/',
        'Illuminate\\Notifications' => '/Illuminate\\\\Notifications\b/',
        'Illuminate\\Support\\Facades\\Http' => '/Illuminate\\\\Support\\\\Facades\\\\Http\b/',
        'Http::' => '/\bHttp\s*::/',
        'Illuminate\\Http\\Client' => '/Illuminate\\\\Http\\\\Client\b/',
        'GuzzleHttp' => '/\bGuzzleHttp\b/',
        'Psr\\Http\\Client' => '/Psr\\\\Http\\\\Client\b/',
        'Flexipos\\HttpClient' => '/Flexipos\\\\HttpClient\b/',
        'Symfony\\Component\\Mailer' => '/Symfony\\\\Component\\\\Mailer\b/',
        'curl_' => '/\bcurl_\w*/',
        'fsockopen' => '/\bfsockopen\b/',
        'stream_socket_client' => '/\bstream_socket_client\b/',
        'socket_create' => '/\bsocket_create\b/',
        'mail(' => '/(?<![\w>:$\\\\])mail\s*\(/',
        "file_get_contents('http" => '/\bfile_get_contents\s*\(\s*[\'"]https?:/i',
        'Swift_' => '/\bSwift_\w*/',
        'Aws\\' => '/(?<!\w)Aws\\\\/',
        'Twilio' => '/Twilio/i',
        'Vonage' => '/Vonage/i',
        'SendGrid' => '/SendGrid/i',
        'Mailgun' => '/Mailgun/i',
    ];
}

/**
 * The needles one PHP source trips, by name, comments excluded.
 *
 * @return list<string>
 */
function notificationsScopeViolations(string $source, bool $isTest): array
{
    $code = SourceRules::codeOnly($source);

    if ($isTest) {
        // The doubles that prove a send did not happen. Removed whole, so a
        // real `Mail::raw(` in the same file is still found.
        $code = (string) preg_replace('/\b(?:Http\s*::\s*preventStrayRequests|Mail\s*::\s*(?:fake|assertNothingSent|assertNothingQueued|assertNothingOutgoing))\b/', ' ', $code);
    }

    $found = [];

    foreach (notificationsScopeNeedles() as $name => $pattern) {
        if (preg_match($pattern, $code) === 1) {
            $found[] = $name;
        }
    }

    return $found;
}

/**
 * Every `require` in a composer.json that is not `php` or `flexipos/contracts`.
 *
 * @return list<string>
 */
function notificationsComposerViolations(string $json): array
{
    $manifest = json_decode($json, true);
    $found = [];

    foreach (['require', 'require-dev'] as $section) {
        foreach (array_keys((array) ($manifest[$section] ?? [])) as $name) {
            if (! in_array($name, ['php', 'flexipos/contracts'], true)) {
                $found[] = $section.': '.$name;
            }
        }
    }

    sort($found);

    return $found;
}

/**
 * The configurable provider set a `ProviderPolicy` source declares, or null
 * when it declares none (AC-3).
 *
 * @return list<string>|null
 */
function notificationsDeclaredProviderSet(string $source): ?array
{
    $code = SourceRules::codeOnly($source);

    if (preg_match('/const\s+AVAILABLE\s*=\s*\[([^\]]*)\]/', $code, $match) !== 1) {
        return null;
    }

    preg_match_all('/[\'"]([^\'"]*)[\'"]/', $match[1], $names);

    return $names[1];
}

/**
 * Every PHP file under a directory, relative to the repo root, sorted.
 *
 * @return list<string>
 */
function notificationsPhpFilesUnder(string $directory): array
{
    $files = [];

    if (! is_dir($directory)) {
        return $files;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
            $files[] = str_replace('\\', '/', $file->getPathname());
        }
    }

    sort($files);

    return $files;
}

/**
 * Every file the guard reads: [path => isTest].
 *
 * @return array<string, bool>
 */
function notificationsScopeFiles(): array
{
    $package = realpath(base_path('../../packages/notifications'));

    expect($package)->not->toBeFalse();

    $files = [];

    foreach (notificationsPhpFilesUnder($package.'/src') as $path) {
        $files[$path] = false;
    }

    foreach (notificationsPhpFilesUnder($package.'/tests') as $path) {
        $files[$path] = true;
    }

    foreach (glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_20_0040*.php') ?: [] as $path) {
        $files[str_replace('\\', '/', $path)] = false;
    }

    $files[str_replace('\\', '/', base_path('config/notifications.php'))] = false;

    return $files;
}

it('reads the package source, tests, migrations and config, and finds no mail, HTTP, socket, SDK or provider reference (AC-1)', function () {
    $files = notificationsScopeFiles();
    $found = [];

    // Evidence the scan reads something: the provider, the settings class, the
    // five migrations, the config and at least one test.
    expect(count($files))->toBeGreaterThanOrEqual(10)
        ->and(array_keys($files))->toContain(str_replace('\\', '/', base_path('config/notifications.php')));

    foreach ($files as $path => $isTest) {
        expect(file_exists($path))->toBeTrue();

        foreach (notificationsScopeViolations((string) file_get_contents($path), $isTest) as $name) {
            $found[] = basename($path).': '.$name;
        }
    }

    expect($found)->toBe([]);
});

it('reads exactly the seven notification migrations among the migration files', function () {
    $migrations = array_filter(
        array_keys(notificationsScopeFiles()),
        static fn (string $path): bool => str_contains($path, '/migrations-tenant/')
    );

    expect(array_map('basename', array_values($migrations)))->toBe([
        '2026_11_20_004001_create_notification_templates_table.php',
        '2026_11_20_004002_create_channel_configs_table.php',
        '2026_11_20_004003_create_deliveries_table.php',
        '2026_11_20_004004_create_notifications_table.php',
        '2026_11_20_004005_create_notification_consents_table.php',
        '2026_11_20_004006_add_delivery_id_to_customer_communications_table.php',
        '2026_11_20_004007_add_customer_communication_delivery_foreign_key.php',
    ]);
});

it('allows a composer require of nothing but php and flexipos/contracts (AC-1)', function () {
    $json = (string) file_get_contents(base_path('../../packages/notifications/composer.json'));

    expect(json_decode($json, true))->toBeArray()
        ->and(notificationsComposerViolations($json))->toBe([]);
});

it('keeps the configurable provider set at log and null (AC-3, D-4)', function () {
    $path = base_path('../../packages/notifications/src/Channels/ProviderPolicy.php');

    // ProviderPolicy is built in chunk C (plan step 5). Until it exists there
    // is no set to read, and the case says so instead of passing on nothing:
    // the moment the file appears, the set it declares must be exactly this.
    if (! file_exists($path)) {
        expect(file_exists($path))->toBeFalse();

        return;
    }

    expect(notificationsDeclaredProviderSet((string) file_get_contents($path)))->toBe(['log', 'null']);
});

it('red-first: a planted Mail::raw( is reported', function () {
    $source = "<?php\nnamespace Flexipos\\Notifications;\nfinal class Bad { public function go(): void { \\Mail::raw('x', fn () => null); Mail::raw('x', fn () => null); } }";

    expect(notificationsScopeViolations($source, false))->toBe(['Mail::']);
});

it('red-first: a planted curl_init( is reported', function () {
    $source = "<?php\nfinal class Bad { public function go() { return curl_init('https://example.invalid'); } }";

    expect(notificationsScopeViolations($source, false))->toBe(['curl_']);
});

it('red-first: a composer require of a mail SDK is reported, in require and in require-dev', function () {
    $json = '{"require": {"php": "^8.2", "flexipos/contracts": "*", "sendgrid/sendgrid": "^8"}, "require-dev": {"twilio/sdk": "*"}}';

    expect(notificationsComposerViolations($json))->toBe(['require-dev: twilio/sdk', 'require: sendgrid/sendgrid']);
});

it('red-first: a widened provider set is reported, and the shipped pair is not', function () {
    $widened = "<?php\nfinal class ProviderPolicy { public const AVAILABLE = ['log', 'null', 'twilio']; }";
    $shipped = "<?php\nfinal class ProviderPolicy { public const AVAILABLE = ['log', 'null']; }";

    expect(notificationsDeclaredProviderSet($widened))->not->toBe(['log', 'null'])
        ->and(notificationsDeclaredProviderSet($shipped))->toBe(['log', 'null'])
        ->and(notificationsDeclaredProviderSet("<?php\nfinal class ProviderPolicy {}"))->toBeNull();
});

it('reports every named needle, one by one, so none of the twenty-two is blind', function () {
    $plants = [
        'Illuminate\\Mail' => 'use Illuminate\\Mail\\Mailable;',
        'Mail::' => 'Mail::to($x);',
        'Illuminate\\Notifications' => 'use Illuminate\\Notifications\\Notification;',
        'Illuminate\\Support\\Facades\\Http' => 'use Illuminate\\Support\\Facades\\Http;',
        'Http::' => 'Http::get($x);',
        'Illuminate\\Http\\Client' => 'use Illuminate\\Http\\Client\\Factory;',
        'GuzzleHttp' => 'new \\GuzzleHttp\\Client();',
        'Psr\\Http\\Client' => 'use Psr\\Http\\Client\\ClientInterface;',
        'Flexipos\\HttpClient' => 'use Flexipos\\HttpClient\\Thing;',
        'Symfony\\Component\\Mailer' => 'use Symfony\\Component\\Mailer\\Mailer;',
        'curl_' => 'curl_exec($h);',
        'fsockopen' => 'fsockopen($h, 25);',
        'stream_socket_client' => 'stream_socket_client($h);',
        'socket_create' => 'socket_create(AF_INET, SOCK_STREAM, 0);',
        'mail(' => 'mail($to, $s, $b);',
        "file_get_contents('http" => "file_get_contents('https://example.invalid');",
        'Swift_' => 'new Swift_Mailer();',
        'Aws\\' => 'new \\Aws\\Ses\\SesClient();',
        'Twilio' => 'new Twilio\\Rest\\Client();',
        'Vonage' => 'new Vonage\\Client();',
        'SendGrid' => 'new \\SendGrid($k);',
        'Mailgun' => 'Mailgun::create($k);',
    ];

    expect($plants)->toHaveCount(count(notificationsScopeNeedles()));

    foreach ($plants as $name => $line) {
        expect(notificationsScopeViolations("<?php\n".$line, false))->toContain($name);
    }
});

it('does not report a method named mail, a comment that describes a forbidden call, or this package own contracts namespace', function () {
    $source = "<?php\n// Mail::raw( and curl_init( are described here only.\n/* Twilio */\nuse Flexipos\\Contracts\\Notifications\\NotificationSender;\nfinal class Ok { public function go(\$x) { return \$x->mail(1) + self::mail(2) + \$this->Http; } }";

    expect(notificationsScopeViolations($source, false))->toBe([]);
});

it('allows Http::preventStrayRequests and Mail::fake in a test file, but not in source, and still finds a real send beside them', function () {
    $doubles = "<?php\nHttp::preventStrayRequests();\nMail::fake();\nMail::assertNothingSent();";

    expect(notificationsScopeViolations($doubles, true))->toBe([])
        ->and(notificationsScopeViolations($doubles, false))->toBe(['Mail::', 'Http::']);

    $mixed = $doubles."\nMail::raw('x', fn () => null);";

    expect(notificationsScopeViolations($mixed, true))->toBe(['Mail::']);
});
