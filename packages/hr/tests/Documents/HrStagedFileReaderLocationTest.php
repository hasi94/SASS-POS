<?php

namespace Flexipos\Hr\Tests\Documents;

use Flexipos\Hr\Documents\FilesystemStagedFileReader;
use Flexipos\Hr\Documents\StagedFile;
use Flexipos\Hr\Documents\StagedFileReader;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| Where a staged file may live (T-038 code review round 1, W-2)
|--------------------------------------------------------------------------
|
| The staged path is caller-supplied. The reader refuses a path whose real
| path lies under the document store's root (a stored document is never a
| staged file, so another employee's confidential document cannot be
| "re-uploaded" as a harmless one) and a path outside the staging directory.
| Real directories under the system temp path, removed afterwards.
*/

/**
 * The scratch directories this file created, appended to by
 * {@see hrLocationDirectory()} and drained by the `afterEach` below.
 *
 * @return array<int, string>
 */
function &hrLocationScratch(): array
{
    static $paths = [];

    return $paths;
}

function hrLocationDirectory(string $label): string
{
    $path = str_replace(chr(92), '/', sys_get_temp_dir()).'/t038-w2-'.$label.'-'.bin2hex(random_bytes(5));

    mkdir($path, 0775, true);

    $scratch = &hrLocationScratch();
    $scratch[] = $path;

    return $path;
}

/**
 * Remove a scratch tree. A link (a junction on Windows) is removed as itself
 * and never followed.
 */
function hrLocationRemove(string $path): void
{
    if (is_link($path)) {
        @unlink($path) || @rmdir($path);

        return;
    }

    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                hrLocationRemove($path.'/'.$entry);
            }
        }

        @rmdir($path);

        return;
    }

    @unlink($path);
}

function hrLocationLink(string $target, string $link): bool
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return @symlink($target, $link);
    }

    $native = static fn (string $path): string => str_replace('/', chr(92), $path);

    exec('cmd /c mklink /J '.escapeshellarg($native($link)).' '.escapeshellarg($native($target)).' 2>&1', $output, $code);

    return $code === 0 && is_dir($link);
}

afterEach(function () {
    $scratch = &hrLocationScratch();

    foreach ($scratch as $path) {
        hrLocationRemove($path);
    }

    $scratch = [];
});

function hrLocationReader(?string $staging, ?string $root): FilesystemStagedFileReader
{
    return new FilesystemStagedFileReader($staging, $root);
}

/**
 * Every read of the reader, each of which must refuse the staged file.
 */
function hrLocationRefused(StagedFileReader $reader, StagedFile $file): void
{
    $reads = [
        'size' => fn () => $reader->size($file),
        'open' => fn () => $reader->open($file),
        'hash' => fn () => $reader->hash($file),
        'detect' => fn () => $reader->detect($file),
    ];

    foreach ($reads as $name => $read) {
        $refused = HrRefusals::expect(HrRefusal::Validation, $read, $name);

        expect($refused->field)->toBe('file');
    }
}

it('reads an ordinary staged file inside the staging directory (the control)', function () {
    $staging = hrLocationDirectory('staging');
    $reader = hrLocationReader($staging, hrLocationDirectory('root'));

    file_put_contents($staging.'/ok.pdf', HrDocs::pdf());

    $file = new StagedFile($staging.'/ok.pdf', 'ok.pdf');

    expect($reader->size($file))->toBe(strlen(HrDocs::pdf()))
        ->and($reader->hash($file))->toBe(hash('sha256', HrDocs::pdf()))
        ->and($reader->detect($file))->toBe('application/pdf');

    $stream = $reader->open($file);
    expect(stream_get_contents($stream))->toBe(HrDocs::pdf());
    fclose($stream);
});

it('refuses a staged path that is a stored document, in the document root (W-2)', function () {
    $root = hrLocationDirectory('root');
    // Staging is the system temp directory, which contains the root: only the root rule can refuse this.
    $reader = hrLocationReader(sys_get_temp_dir(), $root);

    mkdir($root.'/tenant-a/hr/employee-documents', 0775, true);
    file_put_contents($root.'/tenant-a/hr/employee-documents/01JSTORED', HrDocs::pdf('stored'));

    hrLocationRefused($reader, new StagedFile($root.'/tenant-a/hr/employee-documents/01JSTORED', 'x.pdf'));
});

it('refuses the same stored document named through a dot-dot segment (W-2)', function () {
    $root = hrLocationDirectory('root');
    $reader = hrLocationReader(sys_get_temp_dir(), $root);

    mkdir($root.'/tenant-a/other', 0775, true);
    file_put_contents($root.'/tenant-a/stored', HrDocs::pdf('stored'));

    hrLocationRefused($reader, new StagedFile($root.'/tenant-a/other/../stored', 'x.pdf'));
});

it('refuses the same stored document named through a link into the document root (W-2)', function () {
    $root = hrLocationDirectory('root');
    $staging = hrLocationDirectory('staging');
    $reader = hrLocationReader($staging, $root);

    file_put_contents($root.'/stored', HrDocs::pdf('stored'));

    if (! hrLocationLink($root, $staging.'/alias')) {
        $this->markTestSkipped('This platform or account cannot create a link.');
    }

    // The path is inside the staging directory by name; its real path is inside the root.
    hrLocationRefused($reader, new StagedFile($staging.'/alias/stored', 'x.pdf'));
});

it('refuses a staged path outside the staging directory, including a dot-dot climb out (W-2)', function () {
    $staging = hrLocationDirectory('staging');
    $elsewhere = hrLocationDirectory('elsewhere');
    $reader = hrLocationReader($staging, hrLocationDirectory('root'));

    file_put_contents($elsewhere.'/not-staged.pdf', HrDocs::pdf());

    hrLocationRefused($reader, new StagedFile($elsewhere.'/not-staged.pdf', 'x.pdf'));
    hrLocationRefused($reader, new StagedFile($staging.'/../'.basename($elsewhere).'/not-staged.pdf', 'x.pdf'));
});

it('defaults the staging directory to the system temporary directory (W-2)', function () {
    $inside = hrLocationDirectory('inside');
    file_put_contents($inside.'/a.pdf', HrDocs::pdf());

    expect(hrLocationReader(null, hrLocationDirectory('root'))->size(new StagedFile($inside.'/a.pdf', 'a.pdf')))->toBe(strlen(HrDocs::pdf()));
});

it('refuses a path that does not exist, as unreadable (W-2)', function () {
    $staging = hrLocationDirectory('staging');

    hrLocationRefused(hrLocationReader($staging, hrLocationDirectory('root')), new StagedFile($staging.'/missing.pdf', 'x.pdf'));
});

it('is wired from the configuration: the container reader refuses a path in files.document_root and one outside hr.documents.staging_dir (W-2)', function () {
    $root = hrLocationDirectory('root');
    $staging = hrLocationDirectory('staging');
    $elsewhere = hrLocationDirectory('elsewhere');

    config()->set('files.document_root', $root);
    config()->set('hr.documents.staging_dir', $staging);
    app()->forgetInstance(StagedFileReader::class);

    file_put_contents($root.'/stored', HrDocs::pdf('stored'));
    file_put_contents($elsewhere.'/a.pdf', HrDocs::pdf());
    file_put_contents($staging.'/ok.pdf', HrDocs::pdf());

    $reader = app(StagedFileReader::class);

    try {
        expect($reader->size(new StagedFile($staging.'/ok.pdf', 'ok.pdf')))->toBe(strlen(HrDocs::pdf()));
        hrLocationRefused($reader, new StagedFile($root.'/stored', 'x.pdf'));
        hrLocationRefused($reader, new StagedFile($elsewhere.'/a.pdf', 'x.pdf'));
    } finally {
        app()->forgetInstance(StagedFileReader::class);
    }
});

it('ships a staging directory key that defaults to the system temporary directory (W-2)', function () {
    expect(config('hr.documents'))->toHaveKey('staging_dir')
        ->and(config('hr.documents.staging_dir'))->toBeNull();
});
