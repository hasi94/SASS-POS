<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateEmployeeDocument;

/**
 * Update a document's metadata (T-038 AC-74). The file itself is never
 * replaced: that is a delete and an add.
 */
final class UpdateEmployeeDocument
{
    /**
     * @param  array<array-key, mixed>  $fields  validated by `DocumentInput::update`
     */
    public function __construct(
        public readonly string $documentId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
