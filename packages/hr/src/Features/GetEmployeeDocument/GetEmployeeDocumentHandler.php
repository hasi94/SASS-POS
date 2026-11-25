<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetEmployeeDocument;

use Flexipos\Contracts\Access\EmployeeDirectory;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Documents\DocumentVisibility;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * One document's metadata (T-038 plan step 20, AC-72, AC-73).
 *
 * The list shape plus the owning `employee_id`, and **`notes` only when the
 * actor also holds `hr.employees.view_sensitive`** (a document note is
 * personal text, D-12): without it the key is absent, not null. Never
 * `file_path`, never `checksum`.
 *
 * A document the actor may not see (confidential without
 * `hr.documents.view_confidential`), a soft-deleted one, an unknown id and a
 * document of a soft-deleted employee are all `not_found`: existence is not
 * disclosed. A read writes no audit row; only a download does.
 */
final class GetEmployeeDocumentHandler
{
    public const PERMISSION = HrPermissions::DOCUMENTS_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeDirectory $employees,
        private readonly DocumentRows $documents,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetEmployeeDocument $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $id = Input::id($query->documentId, 'document_id');
        $withNotes = $this->authorize->holds($query->actorId, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

        $row = $this->documents->oneUnlocked($id, $withNotes);

        if ($row === null
            || ! DocumentVisibility::of($this->authorize, $query->actorId)->admits((bool) $row->is_confidential)
            || ! $this->employees->isLive((string) $row->employee_id)) {
            throw Refusals::notFound('document', 'document_id');
        }

        $item = DocumentRows::item($row) + ['employee_id' => (string) $row->employee_id];

        return $withNotes ? $item + ['notes' => $row->notes === null ? null : (string) $row->notes] : $item;
    }
}
