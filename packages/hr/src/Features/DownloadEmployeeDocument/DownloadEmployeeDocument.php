<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DownloadEmployeeDocument;

/**
 * Download one document's bytes (T-038 AC-71, AC-72).
 */
final class DownloadEmployeeDocument
{
    public function __construct(
        public readonly string $documentId,
        public readonly ?string $actorId = null,
    ) {}
}
