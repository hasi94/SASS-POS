<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListExpiringDocuments;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Access\EmployeeIdentity;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Documents\DocumentVisibility;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Documents expiring from today to today plus N days, inclusive (T-038 plan
 * step 21, AC-77, AC-100, AC-104).
 *
 * N is an integer from 1 to 365 (default 30; anything else, including `0`,
 * `366`, `"30"` and an explicit `null`, is `validation`). Already-expired
 * documents are listed only when `include_expired` is `true`, a strict
 * boolean. "Today" is the injectable clock's UTC date, so moving the clock one
 * day moves the window.
 *
 * Ordered by `expiry_date`, then `id`, paged by the keyset cursor. Visibility
 * is in the `WHERE` clause (a confidential document is hidden from a holder of
 * `hr.documents.view` alone), soft-deleted documents are excluded, and so are
 * the documents of an employee who is not live. **That last rule is access's**
 * (D-17): the page is built from batches of documents, each batch's employees
 * are asked of `EmployeeIdentities::identitiesOf`, and a batch is read again
 * past its last row until the page is full or the documents run out, so the
 * dead employees' documents never shorten a page. Each item carries the
 * employee's id, code and display name.
 */
final class ListExpiringDocumentsHandler
{
    public const PERMISSION = HrPermissions::DOCUMENTS_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'expiring_documents';

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly DocumentRows $documents,
        private readonly RunnerClock $clock,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListExpiringDocuments $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $days = Input::integer($query->withinDays, 1, 365, 'within_days');
        $includeExpired = Input::flag($query->includeExpired, 'include_expired');
        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size', 50), (int) $this->config->get('hr.max_page_size', 200));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, 2);

        $today = $this->clock->now()->utc()->startOfDay();
        $from = $includeExpired ? null : $today->format('Y-m-d');
        $to = $today->addDays($days)->format('Y-m-d');
        $confidentialToo = DocumentVisibility::of($this->authorize, $query->actorId)->showsConfidential();

        /** @var list<array{0: object, 1: EmployeeIdentity}> $kept */
        $kept = [];
        $afterExpiry = $after[0] ?? null;
        $afterId = $after[1] ?? null;

        while (count($kept) <= $size) {
            $batch = $this->documents->expiringUnlocked($from, $to, $confidentialToo, $size + 1, $afterExpiry, $afterId);

            if ($batch === []) {
                break;
            }

            $live = $this->employees->identitiesOf(array_values(array_unique(
                array_map(static fn (object $row): string => (string) $row->employee_id, $batch),
            )));

            foreach ($batch as $row) {
                if (isset($live[(string) $row->employee_id])) {
                    $kept[] = [$row, $live[(string) $row->employee_id]];

                    if (count($kept) > $size) {
                        break 2;
                    }
                }
            }

            if (count($batch) < $size + 1) {
                break;
            }

            $last = $batch[count($batch) - 1];
            $afterExpiry = substr((string) $last->expiry_date, 0, 10);
            $afterId = (string) $last->id;
        }

        $hasMore = count($kept) > $size;
        $kept = array_slice($kept, 0, $size);

        $items = [];

        foreach ($kept as [$row, $identity]) {
            $items[] = DocumentRows::item($row) + [
                'employee_id' => $identity->id,
                'employee_code' => $identity->code,
                'employee_display_name' => $identity->displayName,
            ];
        }

        $last = $kept === [] ? null : $kept[count($kept) - 1][0];

        return new Page(
            $items,
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [substr((string) $last->expiry_date, 0, 10), (string) $last->id]) : null,
        );
    }
}
