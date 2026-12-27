<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DownloadEmployeeDocument;

use Flexipos\Contracts\Access\EmployeeDirectory;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Documents\DocumentKeys;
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
use Flexipos\Kernel\Files\DocumentMissing;
use Flexipos\Kernel\Files\DocumentStore;
use Flexipos\Kernel\Files\DocumentStoreFailed;
use Flexipos\Kernel\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Download one document (T-038 plan step 20, AC-70, AC-71, AC-72, D-10,
 * D-32).
 *
 * Order, and why:
 *
 * 1. **Authorize**, then find the document as a reader who may see it: a
 *    soft-deleted one, an unknown id, a confidential one without
 *    `hr.documents.view_confidential` and one of a soft-deleted employee are
 *    all `not_found`, and none of them writes an audit row or asks the store
 *    for anything.
 * 2. **The key is checked before the store is asked** (AC-70): a stored
 *    `file_path` that does not parse, names another tenant or another area is
 *    `document_corrupt` and the store is never called.
 * 3. **The bytes are verified**: the stream is hashed and compared with the
 *    stored SHA-256, then rewound for the caller. A tampered byte and a
 *    missing file are both `document_corrupt`, logged at error level (the
 *    document id only), and return no bytes.
 * 4. **Only a verified download is audited**: one
 *    `employee_document_downloaded` row naming the document id, type and
 *    employee id, and no file name (D-32).
 *
 * The result is an attachment, never inline; nothing here renders a file.
 */
final class DownloadEmployeeDocumentHandler
{
    public const PERMISSION = HrPermissions::DOCUMENTS_VIEW;

    public const ACTION = 'employee_document_downloaded';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeDirectory $employees,
        private readonly DocumentRows $documents,
        private readonly DocumentStore $store,
        private readonly TenantContext $context,
        private readonly AuditTrail $audit,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DownloadEmployeeDocument $query): DownloadEmployeeDocumentResult
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $id = Input::id($query->documentId, 'document_id');

        $row = $this->documents->oneForDownloadUnlocked($id);

        if ($row === null
            || ! DocumentVisibility::of($this->authorize, $query->actorId)->admits((bool) $row->is_confidential)
            || ! $this->employees->isLive((string) $row->employee_id)) {
            throw Refusals::notFound('document', 'document_id');
        }

        $stream = $this->verifiedStream($id, (string) $row->file_path, (string) $row->checksum);

        try {
            $this->tenant->get()->transaction(function () use ($query, $id, $row): void {
                $this->audit->record(
                    HrAuditActions::MODULE,
                    $query->actorId,
                    self::ACTION,
                    HrAuditActions::SUBJECT_DOCUMENT,
                    $id,
                    null,
                    ['employee_id' => (string) $row->employee_id, 'type' => (string) $row->type],
                );
            }, 2);
        } catch (Throwable $failure) {
            fclose($stream);

            throw $failure;
        }

        return new DownloadEmployeeDocumentResult(
            $id,
            (string) $row->original_name,
            (string) $row->mime,
            (int) $row->size_bytes,
            $stream,
        );
    }

    /**
     * Open the stored bytes and prove they are the bytes that were added.
     *
     * @return resource positioned at the first byte
     *
     * @throws HrRefused document_corrupt or storage_unavailable
     */
    private function verifiedStream(string $id, string $key, string $checksum)
    {
        if (! DocumentKeys::belongsToCurrentTenant($key, $this->context)) {
            throw $this->corrupt($id, 'the stored key is not this tenant\'s');
        }

        try {
            $stream = $this->store->open($key);
        } catch (DocumentMissing) {
            throw $this->corrupt($id, 'the stored file is missing');
        } catch (DocumentStoreFailed) {
            throw HrRefused::because(HrRefusal::StorageUnavailable, 'The document store is unavailable.', 'document_id');
        }

        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        $digest = hash_final($hash);

        if (! hash_equals(strtolower($checksum), $digest) || ! rewind($stream)) {
            fclose($stream);

            throw $this->corrupt($id, 'the stored bytes do not match their checksum');
        }

        return $stream;
    }

    private function corrupt(string $id, string $why): HrRefused
    {
        // The document id and the reason only: no name, no key, no checksum.
        $this->logger->error('An HR document failed verification: '.$why.'.', ['document_id' => $id]);

        return HrRefused::because(HrRefusal::DocumentCorrupt, 'The stored document could not be verified.', 'document_id');
    }
}
