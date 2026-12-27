<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Inbox;

use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of one employee's `notifications` rows by the inbox
 * slices (T-040b plan C-9).
 *
 * **Every method takes the employee id and filters by it**, so a slice cannot
 * reach another employee's row through this class: the id comes from the
 * authenticated actor, never from input. The method's name states its lock
 * mode, as in the other rows classes: `ownForUpdate` is the locking read of
 * the write path, the `*Unlocked` methods belong to the list. Rows are
 * written here, never by a handler, because a write slice calls no terminal
 * read of its own.
 *
 * The in-app writer (`InAppWriter`) is the only inserter; nothing here
 * inserts or deletes.
 */
class InboxRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking read: the write path -----------------------------------

    /**
     * The employee's own notification, `FOR UPDATE`. A row that exists but
     * belongs to someone else is not found, so existence is not disclosed.
     */
    public function ownForUpdate(string $id, string $employeeId): ?object
    {
        return $this->own($employeeId)->where('id', $id)->lockForUpdate()->first();
    }

    // -- Writes -----------------------------------------------------------

    /**
     * Set `read_at` on one own row that is still unread. Returns whether a
     * row changed.
     */
    public function markRead(string $id, string $employeeId, string $at): bool
    {
        return $this->own($employeeId)
            ->where('id', $id)
            ->whereNull('read_at')
            ->update(['read_at' => $at, 'updated_at' => $at]) > 0;
    }

    /**
     * Set `read_at` on every unread row of the employee, in one statement.
     * Returns how many rows changed.
     */
    public function markAllRead(string $employeeId, string $at): int
    {
        return $this->own($employeeId)
            ->whereNull('read_at')
            ->update(['read_at' => $at, 'updated_at' => $at]);
    }

    // -- Plain reads ------------------------------------------------------

    /**
     * One keyset page, newest first by (`created_at`, `id`) descending.
     *
     * @param  bool|null  $unread  true for unread rows, false for read ones, null for both
     * @param  array{0: string, 1: string}|null  $after  the (`created_at`, `id`) of the last row of the previous page
     * @return list<object>
     */
    public function pageUnlocked(string $employeeId, ?bool $unread, int $limit, ?array $after): array
    {
        $query = $this->own($employeeId);

        if ($unread === true) {
            $query->whereNull('read_at');
        } elseif ($unread === false) {
            $query->whereNotNull('read_at');
        }

        if ($after !== null) {
            [$createdAt, $id] = $after;

            $query->where(static function (Builder $keyset) use ($createdAt, $id): void {
                $keyset->where('created_at', '<', $createdAt)
                    ->orWhere(static function (Builder $tie) use ($createdAt, $id): void {
                        $tie->where('created_at', '=', $createdAt)->where('id', '<', $id);
                    });
            });
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->all();
    }

    /**
     * How many rows of the employee are unread, whatever page or filter is
     * asked for.
     */
    public function unreadCountUnlocked(string $employeeId): int
    {
        return $this->own($employeeId)->whereNull('read_at')->count();
    }

    private function own(string $employeeId): Builder
    {
        return $this->tenant->get()->table('notifications')->where('recipient_employee_id', $employeeId);
    }
}
