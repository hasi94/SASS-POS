<?php

declare(strict_types=1);

namespace Flexipos\Kernel\Files;

/**
 * What a {@see DocumentStore} actually wrote for one `put` (T-038 review W-3).
 *
 * The store counts and hashes the bytes it copied, so a caller that checked a
 * file's size and checksum earlier can compare them with what reached the
 * store, and notice a file that was swapped or grown in between.
 */
final readonly class StoredDocument
{
    /**
     * @param  int  $size  the number of bytes written
     * @param  string  $checksum  the lower-case SHA-256 hex digest of those bytes
     */
    public function __construct(
        public int $size,
        public string $checksum,
    ) {}
}
