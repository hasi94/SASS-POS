<?php

declare(strict_types=1);

namespace Flexipos\Hr\Documents;

use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `employee_documents` table (T-038 plan Ruling
 * 7, the `ProfileRows` construction).
 *
 * **A write handler never builds a query on this table and never calls a
 * terminal read on one**: it calls a method here whose name states its lock
 * mode. `*ForUpdate` are the locking reads of the write path; `*Unlocked`
 * are the plain reads of the read slices.
 *
 * **Reads name their columns, and the storage columns are a separate list.**
 * The list and detail reads select {@see self::LISTED} (and `notes` only when
 * the caller may see it); `file_path` and `checksum` are selected by
 * {@see self::oneForDownloadUnlocked()} alone, because only a download needs
 * them and nothing a caller receives from any other read can carry them
 * (AC-70, AC-73, AC-89).
 *
 * Every read of a document excludes a soft-deleted row. Whether the
 * document's employee is live is not a join: employees belong to access, and
 * the handlers ask its published contract (D-17).
 */
class DocumentRows
{
    /** What a list item shows (AC-73); never `file_path`, never `checksum`. */
    public const LISTED = [
        'id', 'employee_id', 'type', 'title', 'original_name', 'mime', 'size_bytes',
        'issue_date', 'expiry_date', 'is_confidential', 'created_at',
    ];

    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** The target of a write, live only, `FOR UPDATE`. */
    public function liveForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
    }

    /**
     * How many live documents an employee holds, counted over the locked
     * rows, so two adds at the limit serialise (AC-68, AC-80).
     *
     * **Not verified under the engine hold (review W-4).** On a first add there
     * are no rows to lock, so the read takes only a gap lock, and a gap lock
     * does not stop a second transaction taking the same gap. Two adds at the
     * limit are therefore resolved by InnoDB's deadlock detection plus the one
     * transaction retry, never by this lock alone. That behaviour is NOT
     * VERIFIED while ENGINE_HOLD stands; the held [ENGINE] case in
     * HrSchemaEngineTest is the check to run when it is lifted.
     */
    public function liveCountForEmployeeForUpdate(string $employeeId): int
    {
        return count($this->query()
            ->where('employee_id', $employeeId)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all());
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(array $row): void
    {
        $this->query()->insert($row);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->query()->where('id', $id)->update($changes);
    }

    // -- Plain reads: the read slices only --------------------------------

    /**
     * One live document with the listed columns, plus `notes` when asked.
     */
    public function oneUnlocked(string $id, bool $withNotes): ?object
    {
        return $this->query()
            ->select($withNotes ? [...self::LISTED, 'notes'] : self::LISTED)
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * One live document with what a download needs: the listed columns and
     * the two storage columns. **The only read that selects them.**
     */
    public function oneForDownloadUnlocked(string $id): ?object
    {
        return $this->query()
            ->select([...self::LISTED, 'file_path', 'checksum'])
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * One page of an employee's live documents, by `created_at, id`.
     *
     * @param  bool  $confidentialToo  false hides every confidential document
     * @return list<object>
     */
    public function pageUnlocked(string $employeeId, ?string $type, bool $confidentialToo, int $limit, ?string $afterCreatedAt, ?string $afterId): array
    {
        $query = $this->query()
            ->select(self::LISTED)
            ->where('employee_id', $employeeId)
            ->whereNull('deleted_at');

        if ($type !== null) {
            $query->where('type', $type);
        }

        if (! $confidentialToo) {
            $query->where('is_confidential', false);
        }

        if ($afterCreatedAt !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterCreatedAt, $afterId): void {
                $keyset->where('created_at', '>', $afterCreatedAt)
                    ->orWhere(static function (Builder $tie) use ($afterCreatedAt, $afterId): void {
                        $tie->where('created_at', $afterCreatedAt)->where('id', '>', $afterId);
                    });
            });
        }

        return array_values($query->orderBy('created_at')->orderBy('id')->limit($limit)->get()->all());
    }

    /**
     * One batch of live documents expiring in a window, by `expiry_date, id`,
     * of **any** employee: the caller keeps the live employees' rows.
     *
     * @param  ?string  $from  the first day of the window, inclusive; null for no lower bound (expired ones too)
     * @param  string  $to  the last day, inclusive
     * @return list<object>
     */
    public function expiringUnlocked(?string $from, string $to, bool $confidentialToo, int $limit, ?string $afterExpiry, ?string $afterId): array
    {
        $query = $this->query()
            ->select(self::LISTED)
            ->whereNull('deleted_at')
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', $to);

        if ($from !== null) {
            $query->where('expiry_date', '>=', $from);
        }

        if (! $confidentialToo) {
            $query->where('is_confidential', false);
        }

        if ($afterExpiry !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterExpiry, $afterId): void {
                $keyset->where('expiry_date', '>', $afterExpiry)
                    ->orWhere(static function (Builder $tie) use ($afterExpiry, $afterId): void {
                        $tie->where('expiry_date', $afterExpiry)->where('id', '>', $afterId);
                    });
            });
        }

        return array_values($query->orderBy('expiry_date')->orderBy('id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /**
     * The writable fields of a stored document in the form
     * {@see DocumentInput} normalises to: the current state an update merges
     * onto and an audit row shows (before masking), so a no-change request
     * compares equal to it. Storage columns are not part of it.
     *
     * @return array<string, mixed>
     */
    public static function state(object $row): array
    {
        return [
            'type' => (string) $row->type,
            'title' => (string) $row->title,
            'issue_date' => self::date($row->issue_date ?? null),
            'expiry_date' => self::date($row->expiry_date ?? null),
            'is_confidential' => (bool) $row->is_confidential,
            'notes' => isset($row->notes) ? (string) $row->notes : null,
        ];
    }

    /**
     * The list shape of a row (AC-73). `notes` is added by the caller that
     * may show it, in the detail only.
     *
     * @return array<string, mixed>
     */
    public static function item(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'type' => (string) $row->type,
            'title' => (string) $row->title,
            'original_name' => (string) $row->original_name,
            'mime' => (string) $row->mime,
            'size_bytes' => (int) $row->size_bytes,
            'issue_date' => self::date($row->issue_date ?? null),
            'expiry_date' => self::date($row->expiry_date ?? null),
            'is_confidential' => (bool) $row->is_confidential,
            'created_at' => (string) $row->created_at,
        ];
    }

    private static function date(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('employee_documents');
    }
}
