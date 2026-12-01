<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetEmployeeDocument;

/**
 * Read one document's metadata (T-038 AC-72, AC-73).
 */
final class GetEmployeeDocument
{
    public function __construct(
        public readonly string $documentId,
        public readonly ?string $actorId = null,
    ) {}
}
