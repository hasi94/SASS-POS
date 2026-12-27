<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;

require_once __DIR__.'/../Support/notifications-source-scanner.php';
require_once __DIR__.'/../Support/notifications-source-scanner-more.php';

/*
|--------------------------------------------------------------------------
| T-040 QA: one door per notification table (closes a flagged gap)
|--------------------------------------------------------------------------
|
| The developer's source rules fix ONE writer for `deliveries` (AC-82) and
| keep the tables out of other packages (AC-6), but nothing stops a second
| class inside the package from writing `channel_configs` (is_active,
| credentials, bypassing AC-118 and the vault), `notification_templates`
| (a delete would break AC-38) or `notification_consents`. (`notifications` is not guarded here: the bare word is also a module name in permission and audit literals, so the scanner cannot tell the table from prose.) Measured by
| planting such a write: all five existing scanners report zero findings.
|
| This rule names the files of the package's production source that name each
| table, and demands the one door each. It is proved twice: exact on the real
| tree, and reporting a planted second door in a temporary tree. A table name
| assembled at run time is not seen (the scanner's own stated limit).
|
| Production code only. No process is spawned.
*/

const QA_DOORS = [
    'channel_configs' => ['packages/notifications/src/Channels/ChannelConfigRows.php'],
    'notification_templates' => ['packages/notifications/src/Templates/TemplateRows.php'],
    'notification_consents' => ['packages/notifications/src/Consent/ConsentRows.php'],
];

/**
 * Per guarded table, the package source files that name it, relative path.
 *
 * @return array<string, list<string>>
 */
function qaDoorsMap(string $root): array
{
    $map = array_fill_keys(array_keys(QA_DOORS), []);

    foreach (notifScanProduction($root) as $path => $source) {
        if (! str_starts_with($path, 'packages/notifications/src/')) {
            continue;
        }

        foreach (notifScanTablesInSource($source, array_keys(QA_DOORS)) as $table) {
            $map[$table][] = $path;
        }
    }

    return $map;
}

it('the package names channel_configs, templates, and consents in exactly one class each', function () {
    $map = qaDoorsMap(dirname(__DIR__, 4));

    foreach (QA_DOORS as $table => $doors) {
        expect($map[$table])->toBe($doors, "doors of [{$table}]");
    }
});

it('control: a second class naming one of the tables is reported as an extra door', function (string $table) {
    $root = sys_get_temp_dir().'/qa_doors_'.bin2hex(random_bytes(6));

    try {
        foreach (QA_DOORS as $doors) {
            foreach ($doors as $door) {
                File::ensureDirectoryExists(dirname($root.'/'.$door));
                file_put_contents($root.'/'.$door, "<?php\nDB::table('".array_search($doors, QA_DOORS, true)."')->update([]);\n");
            }
        }

        $plant = 'packages/notifications/src/Features/Plant/PlantHandler.php';
        File::ensureDirectoryExists(dirname($root.'/'.$plant));
        file_put_contents($root.'/'.$plant, "<?php\n\$c->table('{$table}')->where('id', 1)->update(['is_active' => true]);\n");

        $map = qaDoorsMap($root);
    } finally {
        File::deleteDirectory($root);
    }

    $found = $map[$table];
    sort($found);
    $expected = [...QA_DOORS[$table], 'packages/notifications/src/Features/Plant/PlantHandler.php'];
    sort($expected);

    expect($found)->toBe($expected)
        ->and(array_keys(array_filter($map, static fn (array $files): bool => count($files) > 1)))->toBe([$table]);
})->with(array_keys(QA_DOORS));
