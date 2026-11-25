<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeleteEmployeeDocument;

/**
 * Soft-delete a document (T-038 AC-76). The stored bytes are retained.
 */
final class DeleteEmployeeDocument
{
    public function __construct(
        public readonly string $documentId,
        public readonly ?string $actorId = null,
    ) {}
}
