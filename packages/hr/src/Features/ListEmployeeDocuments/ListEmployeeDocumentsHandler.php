<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListEmployeeDocuments;

use Flexipos\Contracts\Access\EmployeeDirectory;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Documents\DocumentType;
use Flexipos\Hr\Documents\DocumentVisibility;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Flexipos\Hr\Support\Refusals;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * The documents of one employee the actor may see, oldest first
 * (`created_at`, then `id`), paged by an opaque keyset cursor (T-038 plan
 * step 20, AC-72, AC-73, AC-76, AC-78, AC-104).
 *
 * Visibility is in the `WHERE` clause (a confidential document is absent for
 * a holder of `hr.documents.view` alone, never filtered afterwards, so a page
 * is never short by it), soft-deleted rows are excluded, and an unknown or
 * soft-deleted employee is `not_found`. An employee with no documents (or no
 * profile) is an empty page, not an error (AC-78).
 *
 * **Nothing a list returns names a storage column**: items come from
 * `DocumentRows::item()`, which has no `file_path`, no `checksum` and no
 * `notes`. The `notes` of a document are in the detail read only.
 */
final class ListEmployeeDocumentsHandler
{
    public const PERMISSION = HrPermissions::DOCUMENTS_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'employee_documents';

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeDirectory $employees,
        private readonly DocumentRows $documents,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListEmployeeDocuments $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $employeeId = Input::id($query->employeeId, 'employee_id');
        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size', 50), (int) $this->config->get('hr.max_page_size', 200));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, 2);
        $type = self::type($query->filters);

        if (! $this->employees->isLive($employeeId)) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $rows = $this->documents->pageUnlocked(
            $employeeId,
            $type,
            DocumentVisibility::of($this->authorize, $query->actorId)->showsConfidential(),
            $size + 1,
            $after[0] ?? null,
            $after[1] ?? null,
        );

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);

        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(DocumentRows::item(...), $rows),
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [(string) $last->created_at, (string) $last->id]) : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $filters
     *
     * @throws HrRefused validation
     */
    private static function type(array $filters): ?string
    {
        Fields::only($filters, ['type']);

        if (! array_key_exists('type', $filters)) {
            return null;
        }

        return Input::enum($filters['type'], DocumentType::class, 'type')->value;
    }
}
