<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeleteEmployeeDocument;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Documents\DocumentVisibility;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Soft-delete a document (T-038 plan step 21, AC-76, AC-87, D-31, D-47).
 *
 * `hr.documents.manage` plus the view tier of the document (D-47): a document
 * the actor cannot see is `not_found`, as is one already deleted, so a second
 * delete is `not_found`. `deleted_at` is set and the row stays. **The stored
 * bytes are retained**: this handler never calls the document store (no purge
 * is built, D-31), and no row is ever hard-deleted.
 *
 * The audit row names the document, its employee, type, title, dates and
 * confidentiality, and never the file name, the key, the checksum or the
 * notes (D-32, AC-89).
 */
final class DeleteEmployeeDocumentHandler
{
    public const PERMISSION = HrPermissions::DOCUMENTS_MANAGE;

    public const ACTION = 'employee_document_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly DocumentRows $documents,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeleteEmployeeDocument $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->documentId, 'document_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->documents->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('document', 'document_id');
            }

            if (! $this->employees->holdLive((string) $row->employee_id)
                || ! DocumentVisibility::of($this->authorize, $command->actorId)->admits((bool) $row->is_confidential)) {
                throw Refusals::notFound('document', 'document_id');
            }

            $now = $this->clock->timestamp();

            $this->documents->update($id, [
                'deleted_at' => $now,
                'updated_by' => $command->actorId,
                'updated_at' => $now,
            ]);

            $state = ['employee_id' => (string) $row->employee_id] + array_diff_key(DocumentRows::state($row), ['notes' => true]);

            $this->audit->record(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DOCUMENT,
                $id,
                $state + ['deleted_at' => null],
                $state + ['deleted_at' => $now],
            );
        }, 2);
    }
}
