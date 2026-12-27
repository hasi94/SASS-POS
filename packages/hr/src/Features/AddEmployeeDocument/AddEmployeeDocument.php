<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\AddEmployeeDocument;

use Flexipos\Hr\Documents\StagedFile;

/**
 * Add a document to a live employee (T-038 AC-65 to AC-70, AC-75).
 *
 * `fields` is the metadata body (`type`, `title`, and optionally
 * `issue_date`, `expiry_date`, `is_confidential`, `notes`); the file arrives
 * as a {@see StagedFile} the caller has already placed on local disk. No
 * storage field (`file_path`, `checksum`) is accepted: the server mints them.
 */
final class AddEmployeeDocument
{
    /**
     * @param  array<array-key, mixed>  $fields  validated by `DocumentInput::add`
     */
    public function __construct(
        public readonly string $employeeId,
        public readonly array $fields,
        public readonly StagedFile $file,
        public readonly ?string $actorId = null,
    ) {}
}
