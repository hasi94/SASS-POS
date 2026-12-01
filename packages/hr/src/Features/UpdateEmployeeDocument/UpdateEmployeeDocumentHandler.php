<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateEmployeeDocument;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Audit\RedactingAuditTrail;
use Flexipos\Hr\Documents\DocumentInput;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Documents\DocumentVisibility;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Update a document's metadata (T-038 plan step 21, AC-74, AC-75, AC-89,
 * D-33, D-39, D-47).
 *
 * The caller needs `hr.documents.manage` **and** the view tier of the
 * document (D-47): a document the actor cannot see is `not_found`, so a holder
 * of `manage` alone gets `not_found` for every document, and the existence of
 * a confidential one is not disclosed. The tier is checked on the document as
 * stored, under its row lock, before anything is merged.
 *
 * The body is parsed twice, as the profile update's is: once on its own before
 * any state is read (an unknown or forbidden field, a bad value), then against
 * the stored state so the cross-field rules (a `medical` document is never
 * non-confidential, an expiry never before the issue date) run on the
 * **merged** result. The file, `file_path`, `checksum`, `size_bytes`, `mime`,
 * `employee_id` and `original_name` are `not_updatable_here`.
 *
 * Marking a document confidential needs nothing extra; declassifying one
 * needs `hr.documents.view_confidential` (see
 * {@see DocumentVisibility::mayChangeConfidentiality()}).
 *
 * A request that changes nothing succeeds, writes no audit row and leaves
 * `updated_at` and `updated_by` alone. A change sets `updated_by` to the actor
 * and moves `updated_at`. The audit row has the metadata before and after,
 * `notes` masked by the writer, and no `original_name` (D-32).
 */
final class UpdateEmployeeDocumentHandler
{
    public const PERMISSION = HrPermissions::DOCUMENTS_MANAGE;

    public const ACTION = 'employee_document_updated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly DocumentRows $documents,
        private readonly RunnerClock $clock,
        private readonly RedactingAuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(UpdateEmployeeDocument $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->documentId, 'document_id');

        // Stateless pass: shape, forbidden keys and what the request alone breaks.
        DocumentInput::update($command->fields, []);

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->documents->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('document', 'document_id');
            }

            $visibility = DocumentVisibility::of($this->authorize, $command->actorId);

            if (! $this->employees->holdLive((string) $row->employee_id) || ! $visibility->admits((bool) $row->is_confidential)) {
                throw Refusals::notFound('document', 'document_id');
            }

            $current = DocumentRows::state($row);
            $parsed = DocumentInput::update($command->fields, $current);

            $changes = [];

            foreach ($parsed['patch'] as $field => $value) {
                if ($value !== $current[$field]) {
                    $changes[$field] = $value;
                }
            }

            if ($changes === []) {
                return;
            }

            if (isset($changes['is_confidential'])
                && ! $visibility->mayChangeConfidentiality((bool) $current['is_confidential'], (bool) $changes['is_confidential'])) {
                throw HrRefused::because(
                    HrRefusal::NotPermitted,
                    'The permission ['.HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL.'] is required.',
                    null,
                    ['permission' => HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL],
                );
            }

            $this->documents->update($id, $changes + [
                'updated_by' => $command->actorId,
                'updated_at' => $this->clock->timestamp(),
            ]);

            $this->audit->recordRedacted(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DOCUMENT,
                $id,
                $current,
                $parsed['merged'],
                ['notes'],
            );
        }, 2);
    }
}
