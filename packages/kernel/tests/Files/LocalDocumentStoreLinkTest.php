<?php

use Flexipos\Kernel\Files\DocumentStoreFailed;
use Flexipos\Kernel\Files\LocalDocumentStore;

/*
 * T-038 review W-5, the real-path half. It makes a directory link, which on
 * Windows means starting a child process (a junction needs no privilege), so
 * it lives in its own file: that file is in the toolchain group and the rest of
 * LocalDocumentStoreTest stays in the fast loop.
 */

/**
 * A directory link: a symbolic link, or on Windows a junction. False when
 * neither could be made.
 */
function localDocumentStoreLinkMake(string $target, string $link): bool
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return @symlink($target, $link);
    }

    $native = static fn (string $path): string => str_replace('/', chr(92), $path);

    exec('cmd /c mklink /J '.escapeshellarg($native($link)).' '.escapeshellarg($native($target)).' 2>&1', $output, $code);

    return $code === 0 && is_dir($link);
}

function localDocumentStoreLinkRemove(string $path): void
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
                localDocumentStoreLinkRemove($path.'/'.$entry);
            }
        }

        @rmdir($path);

        return;
    }

    @unlink($path);
}

it('compares the real paths when the directories exist, so a link cannot hide a web root (W-5)', function () {
    $base = str_replace(chr(92), '/', sys_get_temp_dir()).'/t038-docstore-link-'.bin2hex(random_bytes(6));
    mkdir($base, 0775, true);

    try {
        $web = $base.'/public';
        $link = $base.'/innocent';
        mkdir($web, 0775, true);

        if (! localDocumentStoreLinkMake($web, $link)) {
            $this->markTestSkipped('This platform or account cannot create a link.');
        }

        // The root names the link; its real path is inside the web root.
        expect(fn () => new LocalDocumentStore($link.'/documents', [$web]))->toThrow(DocumentStoreFailed::class)
            ->and(fn () => new LocalDocumentStore($link, [$web]))->toThrow(DocumentStoreFailed::class);

        // And the other way: the web root is named by the link, the root is the real directory.
        expect(fn () => new LocalDocumentStore($web.'/documents', [$link]))->toThrow(DocumentStoreFailed::class);
    } finally {
        // A directory link is removed as itself, never followed.
        localDocumentStoreLinkRemove($base);
    }
});
