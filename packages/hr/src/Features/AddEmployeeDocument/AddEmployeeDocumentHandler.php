<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\AddEmployeeDocument;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Audit\RedactingAuditTrail;
use Flexipos\Hr\Documents\DocumentInput;
use Flexipos\Hr\Documents\DocumentKeys;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Documents\FileRules;
use Flexipos\Hr\Documents\StagedFile;
use Flexipos\Hr\Documents\StagedFileReader;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Files\DocumentStore;
use Flexipos\Kernel\Files\DocumentStoreFailed;
use Flexipos\Kernel\Files\StoredDocument;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Kernel\Tenancy\TenantContext;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Add a document to a live employee (T-038 plan step 19, AC-65 to AC-70,
 * AC-75, AC-78, AC-79, D-9, D-10).
 *
 * Order, and why:
 *
 * 1. **Authorize**, before the staged file is touched, a statement is run or
 *    the store is asked for anything (AC-14).
 * 2. **Pure parsing** of the metadata, then the **file rules**: the size is
 *    decided from the filesystem's report and an empty or over-large file is
 *    refused before one byte is read (AC-67); only then is the content type
 *    detected and the SHA-256 computed. Nothing is stored yet, so every
 *    refusal so far leaves no row and no file.
 * 3. **One transaction**: the employee is held live (shared lock), the
 *    live-document count is taken under a lock (AC-68), the bytes are put
 *    through the store, the row is inserted and the audit row written.
 *
 * **No orphan file** (AC-69, AC-79). The store sits outside the database's
 * transaction, so it is compensated by hand: if anything fails after the
 * bytes were stored (the insert, the audit write, the commit), the bytes are
 * deleted again before the failure is rethrown. A delete that itself fails is
 * logged at error level (the document id only, never the key) and never
 * replaces the failure being reported. A
 * failed `put` is `storage_unavailable` and no row is written. If the
 * transaction is retried (a deadlock), the bytes already stored under the
 * same key are reused, never written twice.
 *
 * **A staged file that changed** (review W-3). The store returns the size and
 * SHA-256 of the bytes it actually wrote; if they differ from the size and
 * checksum checked above, the file was swapped or grown after it was checked,
 * the bytes are deleted again and the add is refused as `validation` on `file`.
 *
 * The key is `<tenant>/hr/employee-documents/<ULID>`, built here from the
 * tenant context and a server-minted ULID; nothing in it comes from the
 * request. The audit row names the document's `original_name` (the only audit
 * row that does, D-32) and never the key, the checksum or any byte; `notes`
 * is masked by the writer.
 */
final class AddEmployeeDocumentHandler
{
    public const PERMISSION = HrPermissions::DOCUMENTS_MANAGE;

    public const ACTION = 'employee_document_added';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly DocumentRows $documents,
        private readonly DocumentStore $store,
        private readonly StagedFileReader $reader,
        private readonly TenantContext $context,
        private readonly ConfigRepository $config,
        private readonly RunnerClock $clock,
        private readonly RedactingAuditTrail $audit,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(AddEmployeeDocument $command): AddEmployeeDocumentResult
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $employeeId = Input::id($command->employeeId, 'employee_id');
        $draft = DocumentInput::add($command->fields);

        $checked = FileRules::check(
            $command->file,
            $this->reader,
            (int) $this->config->get('hr.documents.max_bytes', 10485760),
            array_values(array_map('strval', (array) $this->config->get('hr.documents.allowed_types', ['pdf', 'jpeg', 'png']))),
        );

        $checksum = $this->reader->hash($command->file);
        $originalName = FileRules::originalName($command->file->originalName);

        $id = strtoupper((string) Str::ulid());

        try {
            $key = DocumentKeys::mint($this->context);
        } catch (DocumentStoreFailed) {
            throw $this->storageUnavailable();
        }

        $limit = (int) $this->config->get('hr.documents.per_employee', 100);
        $stored = false;

        try {
            $this->tenant->get()->transaction(function () use ($command, $employeeId, $draft, $checked, $checksum, $originalName, $id, $key, $limit, &$stored): void {
                if (! $this->employees->holdLive($employeeId)) {
                    throw Refusals::notFound('employee', 'employee_id');
                }

                if ($this->documents->liveCountForEmployeeForUpdate($employeeId) >= $limit) {
                    throw HrRefused::because(HrRefusal::DocumentLimit, 'The employee already holds the maximum number of documents.', 'employee_id');
                }

                if (! $stored) {
                    $written = $this->put($key, $command->file);
                    $stored = true;

                    // W-3: the store counted and hashed the bytes it wrote. If they
                    // are not the size and checksum checked above, the staged file
                    // was swapped or grown in between: refuse, and the compensation
                    // below takes the bytes back out.
                    if ($written->size !== $checked['size'] || ! hash_equals($checksum, $written->checksum)) {
                        throw HrRefused::validation('file', 'The uploaded file changed while it was being stored.');
                    }
                }

                $now = $this->clock->timestamp();

                $this->documents->insert([
                    'id' => $id,
                    'employee_id' => $employeeId,
                    'type' => $draft['type'],
                    'title' => $draft['title'],
                    'file_path' => $key,
                    'original_name' => $originalName,
                    'mime' => $checked['mime'],
                    'size_bytes' => $checked['size'],
                    'checksum' => $checksum,
                    'issue_date' => $draft['issue_date'],
                    'expiry_date' => $draft['expiry_date'],
                    'is_confidential' => $draft['is_confidential'],
                    'notes' => $draft['notes'],
                    'created_by' => $command->actorId,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ]);

                // `original_name` appears here and in no other document audit
                // row (D-32); the key, the checksum and the bytes in none.
                $this->audit->recordRedacted(
                    HrAuditActions::MODULE,
                    $command->actorId,
                    self::ACTION,
                    HrAuditActions::SUBJECT_DOCUMENT,
                    $id,
                    null,
                    [
                        'employee_id' => $employeeId,
                        'type' => $draft['type'],
                        'title' => $draft['title'],
                        'original_name' => $originalName,
                        'issue_date' => $draft['issue_date'],
                        'expiry_date' => $draft['expiry_date'],
                        'is_confidential' => $draft['is_confidential'],
                        'notes' => $draft['notes'],
                    ],
                    ['notes'],
                );
            }, 2);
        } catch (Throwable $failure) {
            if ($stored) {
                $this->compensate($key, $id);
            }

            throw $failure;
        }

        return new AddEmployeeDocumentResult($id);
    }

    /**
     * Stream the staged bytes into the store and return what it wrote.
     *
     * @throws HrRefused storage_unavailable
     */
    private function put(string $key, StagedFile $file): StoredDocument
    {
        $stream = $this->reader->open($file);

        try {
            return $this->store->put($key, $stream);
        } catch (DocumentStoreFailed) {
            throw $this->storageUnavailable();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Take the bytes back out of the store after a later step failed. A
     * failure to do so is logged and swallowed: the failure being reported
     * is the one the caller needs.
     */
    private function compensate(string $key, string $documentId): void
    {
        try {
            $this->store->delete($key);
        } catch (Throwable) {
            $this->logger->error('A stored HR document could not be removed after a failed add.', [
                'document_id' => $documentId,
            ]);
        }
    }

    private function storageUnavailable(): HrRefused
    {
        return HrRefused::because(HrRefusal::StorageUnavailable, 'The document store is unavailable.', 'file');
    }
}
