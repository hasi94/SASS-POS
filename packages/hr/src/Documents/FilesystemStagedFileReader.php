<?php

declare(strict_types=1);

namespace Flexipos\Hr\Documents;

use finfo;
use Flexipos\Hr\Exceptions\HrRefused;

/**
 * The real {@see StagedFileReader}: the local filesystem, `hash_file` (which
 * streams) and `finfo` (T-038 plan Ruling 11).
 *
 * A staged file that cannot be read is a `validation` refusal naming the
 * `file` field and nothing about the path.
 *
 * **Where a staged file may live** (review W-2). The path is supplied by the
 * caller, so every read first resolves it with `realpath()` (which follows
 * links and `..`) and refuses it, as an unreadable file, when the real path
 * lies under the document store's root (a stored document is never a staged
 * file) or outside the staging directory. The staging directory defaults to
 * `sys_get_temp_dir()`; the container binds this class with
 * `hr.documents.staging_dir` and `files.document_root`. A reader built with no
 * document root checks only the staging directory, which is for unit tests.
 */
final class FilesystemStagedFileReader implements StagedFileReader
{
    public function __construct(
        private readonly ?string $stagingDirectory = null,
        private readonly ?string $documentRoot = null,
    ) {}

    public function size(StagedFile $file): int
    {
        $path = $this->locate($file);

        clearstatcache(true, $path);

        $size = @filesize($path);

        if ($size === false) {
            throw self::unreadable();
        }

        return $size;
    }

    public function open(StagedFile $file)
    {
        $stream = @fopen($this->locate($file), 'rb');

        if ($stream === false) {
            throw self::unreadable();
        }

        return $stream;
    }

    public function hash(StagedFile $file): string
    {
        $digest = @hash_file('sha256', $this->locate($file));

        if ($digest === false) {
            throw self::unreadable();
        }

        return $digest;
    }

    public function detect(StagedFile $file): ?string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($this->locate($file));

        return $mime === false || $mime === '' ? null : $mime;
    }

    /**
     * The real path of a staged file that may be read.
     *
     * @throws HrRefused validation, for a file that does not exist, lies in the document root or lies outside the staging directory
     */
    private function locate(StagedFile $file): string
    {
        $real = is_file($file->path) ? @realpath($file->path) : false;

        if ($real === false) {
            throw self::unreadable();
        }

        $real = self::canonical($real);

        $staging = @realpath($this->stagingDirectory ?? sys_get_temp_dir());

        if ($staging === false || ! self::isInside($real, self::canonical($staging))) {
            throw self::unreadable();
        }

        if ($this->documentRoot !== null && $this->documentRoot !== '') {
            $root = @realpath($this->documentRoot);

            if (self::isInside($real, self::canonical($root === false ? $this->documentRoot : $root))) {
                throw self::unreadable();
            }
        }

        return $real;
    }

    private static function canonical(string $path): string
    {
        return rtrim(str_replace(chr(92), '/', $path), '/');
    }

    /**
     * Below a directory (never equal to it). Case-insensitive on Windows only,
     * where the filesystem is.
     */
    private static function isInside(string $path, string $directory): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $directory = strtolower($directory);
        }

        return str_starts_with($path, $directory.'/');
    }

    private static function unreadable(): HrRefused
    {
        return HrRefused::validation('file', 'The uploaded file cannot be read.');
    }
}
