<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use Flexipos\Hr\Documents\DocumentKeys;
use Flexipos\Hr\Documents\StagedFile;
use Flexipos\Hr\Documents\StagedFileReader;
use Flexipos\Hr\Features\AddEmployeeDocument\AddEmployeeDocument;
use Flexipos\Hr\Features\AddEmployeeDocument\AddEmployeeDocumentHandler;
use Flexipos\Kernel\Files\DocumentStore;
use Flexipos\Kernel\Files\InMemoryDocumentStore;
use Flexipos\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * What the document slices' tests share (T-038 plan steps 19 to 21): the two
 * spies bound under their contracts, real sample bytes, a stored document
 * seeded the way an add leaves it, and an add through the real handler.
 *
 * **The spies are bound under the interfaces**, so the handler under test
 * resolves them from the container exactly as production resolves its real
 * store and reader. Nothing here writes into the repository: staged files are
 * `HrTempFiles`'s, in the system temp directory.
 */
final class HrDocs
{
    /**
     * Bind a fresh in-memory store and a counting reader for this test.
     *
     * @return array{0: InMemoryDocumentStore, 1: CountingStagedFileReader}
     */
    public static function bind(): array
    {
        $store = new InMemoryDocumentStore;
        $reader = new CountingStagedFileReader;

        app()->instance(DocumentStore::class, $store);
        app()->instance(StagedFileReader::class, $reader);

        return [$store, $reader];
    }

    /**
     * An employee holding exactly these keys; asked again for the same code
     * in one test, the same employee comes back.
     */
    public static function actor(string $code, string ...$keys): string
    {
        $id = HrSeed::connection()->table('employees')->where('code', $code)->value('id');

        return $id !== null ? (string) $id : HrSeed::actor($code, ...$keys);
    }

    public static function pdf(string $marker = ''): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n".$marker;
    }

    public static function png(): string
    {
        return "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";
    }

    public static function staged(?string $bytes = null, string $name = 'contract.pdf'): StagedFile
    {
        return HrTempFiles::stage($bytes ?? self::pdf(), $name);
    }

    /**
     * Add a document through the real handler and return its id.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function add(string $actor, string $employeeId, array $fields = [], ?StagedFile $file = null): string
    {
        return app(AddEmployeeDocumentHandler::class)->handle(new AddEmployeeDocument(
            $employeeId,
            array_merge(['type' => 'contract', 'title' => 'Employment contract'], $fields),
            $file ?? self::staged(),
            $actor,
        ))->documentId;
    }

    /**
     * Seed a stored document the way an add leaves it: the bytes in the
     * store under a key of the current tenant, and a row naming it with the
     * real checksum. Direct inserts, as every other seed here.
     *
     * @param  array<string, mixed>  $overrides  row columns; `bytes` is the stored content
     */
    public static function seed(DocumentStore $store, string $employeeId, array $overrides = []): string
    {
        $bytes = (string) ($overrides['bytes'] ?? self::pdf());
        unset($overrides['bytes']);

        $key = DocumentKeys::mint(app(TenantContext::class));
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $store->put($key, $stream);
        fclose($stream);

        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        HrSeed::connection()->table('employee_documents')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'type' => 'contract',
            'title' => 'Seeded document',
            'file_path' => $key,
            'original_name' => 'seeded.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => strlen($bytes),
            'checksum' => hash('sha256', $bytes),
            'issue_date' => null,
            'expiry_date' => null,
            'is_confidential' => false,
            'notes' => null,
            'created_by' => null,
            'updated_by' => null,
            'created_at' => HrSeed::NOW,
            'updated_at' => HrSeed::NOW,
            'deleted_at' => null,
        ], $overrides));

        return $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function row(string $id): ?array
    {
        return HrSeed::row('employee_documents', $id);
    }
}
