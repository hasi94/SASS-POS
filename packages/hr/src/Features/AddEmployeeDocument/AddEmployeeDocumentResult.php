<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\AddEmployeeDocument;

/**
 * The id of the document an {@see AddEmployeeDocumentHandler} stored.
 */
final readonly class AddEmployeeDocumentResult
{
    public function __construct(public string $documentId) {}
}
