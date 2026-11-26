<?php

namespace Flexipos\Hr\Tests\Documents;

use Flexipos\Hr\Documents\FilesystemStagedFileReader;
use Flexipos\Hr\Documents\StagedFile;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;

/*
| T-038 review W-2, the link half. Making a directory link on Windows starts a
| child process (a junction needs no privilege), so this case lives in its own
| file: that file is in the toolchain group and HrStagedFileReaderLocationTest
| stays in the fast loop.
*/

/**
 * A directory link: a symbolic link, or on Windows a junction. False when
 * neither could be made.
 */
function hrLinkMake(string $target, string $link): bool
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return @symlink($target, $link);
    }

    $native = static fn (string $path): string => str_replace('/', chr(92), $path);

    exec('cmd /c mklink /J '.escapeshellarg($native($link)).' '.escapeshellarg($native($target)).' 2>&1', $output, $code);

    return $code === 0 && is_dir($link);
}

function hrLinkRemove(string $path): void
{
    // A link whose target is already gone (a dangling junction) is neither a file nor a
    // directory to PHP, and is removed as itself.
    if (is_link($path) || (! is_file($path) && ! is_dir($path))) {
        @unlink($path) || @rmdir($path);

        return;
    }

    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                hrLinkRemove($path.'/'.$entry);
            }
        }

        @rmdir($path);

        return;
    }

    @unlink($path);
}

it('refuses the same stored document named through a link into the document root (W-2)', function () {
    $base = str_replace(chr(92), '/', sys_get_temp_dir()).'/t038-w2-link-'.bin2hex(random_bytes(5));
    $root = $base.'/root';
    $staging = $base.'/staging';
    mkdir($root, 0775, true);
    mkdir($staging, 0775, true);

    try {
        file_put_contents($root.'/stored', HrDocs::pdf('stored'));

        if (! hrLinkMake($root, $staging.'/alias')) {
            $this->markTestSkipped('This platform or account cannot create a link.');
        }

        $reader = new FilesystemStagedFileReader($staging, $root);
        $file = new StagedFile($staging.'/alias/stored', 'x.pdf');

        // The path is inside the staging directory by name; its real path is inside the root.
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
    } finally {
        hrLinkRemove($base);
    }
});
