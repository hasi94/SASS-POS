<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rows;

use Flexipos\Hr\Leave\Rules\TypeInput;
use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every read and write of the `leave_types` table (T-044 plan Ruling 4, the
 * `ShiftRows` construction).
 *
 * **A write handler never builds a query on `leave_types` itself**: it calls a
 * method here, and the method's name states its lock mode. The `*ForUpdate` and
 * `*Shared` methods are the locking reads of the write path; the `*Unlocked`
 * ones are the only plain reads, and belong to the read slices. On the SQLite
 * stand-in a lock compiles to nothing, so the lock's presence is a source
 * construction and its effect is `[ENGINE]`, NOT VERIFIED while the engine hold
 * stands.
 *
 * **Not final, on purpose**: a test replaces a read with a blind one to prove
 * the unique index on `code` catches what a racing pre-check misses.
 */
class TypeRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** The target of a type write, live only, `FOR UPDATE`: a type writer never takes an employee row. */
    public function liveForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
    }

    /** A live type under a shared lock: the type a request, a grant or an adjustment is about to use. */
    public function liveByIdShared(string $id): ?object
    {
        return $this->query()->where('id', $id)->whereNull('deleted_at')->sharedLock()->first();
    }

    /** A type of any liveness under a shared lock: a decision on a request made under a type since deactivated (AC-17). */
    public function anyByIdShared(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /** The row holding a code, live or soft-deleted: a deleted type keeps its code reserved. */
    public function byCodeShared(string $code): ?object
    {
        return $this->query()->where('code', $code)->sharedLock()->first();
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException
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

    // -- Plain reads: the read slices ------------------------------------

    public function liveByIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->whereNull('deleted_at')->first();
    }

    /**
     * The code of each of these types, live or deleted, keyed by id, no lock:
     * what orders a balance read by code (AC-25).
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function codesUnlocked(array $ids): array
    {
        $codes = [];

        foreach ($this->query()->select(['id', 'code'])->whereIn('id', $ids)->get() as $row) {
            $codes[(string) $row->id] = (string) $row->code;
        }

        return $codes;
    }

    /**
     * One keyset page of live types, `ORDER BY code, id`, after the cursor
     * (AC-19). `$filters` are validated and in final form; the name is matched
     * case-insensitively with `%`, `_` and the escape character taken literally.
     *
     * @param  array<string, mixed>  $filters
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterCode, ?string $afterId): array
    {
        $query = $this->query()->whereNull('deleted_at');

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $filters['is_active']);
        }

        if (isset($filters['name'])) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower((string) $filters['name'])).'%';
            $query->whereRaw("lower(name) like ? escape '!'", [$like]);
        }

        if ($afterCode !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterCode, $afterId): void {
                $keyset->where('code', '>', $afterCode)
                    ->orWhere(static function (Builder $tie) use ($afterCode, $afterId): void {
                        $tie->where('code', $afterCode)->where('id', '>', $afterId);
                    });
            });
        }

        return array_values($query->orderBy('code')->orderBy('id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /**
     * What a read returns for one type (AC-19): the entitlement as a
     * four-decimal string, every flag a bool.
     *
     * @return array{id: string, code: string, name: string, is_paid: bool, requires_balance: bool, counts_as: string, allows_half_day: bool, allows_negative_balance: bool, annual_entitlement: string, max_consecutive_days: ?int, is_active: bool}
     */
    public function present(object $row): array
    {
        /** @var object{id: string, code: string, name: string, is_paid: int|bool, requires_balance: int|bool, counts_as: string, allows_half_day: int|bool, allows_negative_balance: int|bool, annual_entitlement: int|float|string, max_consecutive_days: int|string|null, is_active: int|bool} $row */
        return [
            'id' => (string) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'is_paid' => (bool) $row->is_paid,
            'requires_balance' => (bool) $row->requires_balance,
            'counts_as' => (string) $row->counts_as,
            'allows_half_day' => (bool) $row->allows_half_day,
            'allows_negative_balance' => (bool) $row->allows_negative_balance,
            'annual_entitlement' => LeaveDays::fromStored($row->annual_entitlement)->toStored(),
            'max_consecutive_days' => $row->max_consecutive_days === null ? null : (int) $row->max_consecutive_days,
            'is_active' => (bool) $row->is_active,
        ];
    }

    /**
     * What an audit row carries for a type: the read's fields and whether it is
     * deleted. Nothing in it is free text a person typed, beyond the name.
     *
     * @return array<string, mixed>
     */
    public function auditShape(object $row): array
    {
        return $this->present($row) + ['deleted_at' => $row->deleted_at === null ? null : (string) $row->deleted_at];
    }

    /**
     * A stored type as the validated input an update merges into.
     */
    public function inputOf(object $row): TypeInput
    {
        $shape = $this->present($row);

        return new TypeInput(
            $shape['code'],
            $shape['name'],
            $shape['is_paid'],
            $shape['requires_balance'],
            CountsAs::from($shape['counts_as']),
            $shape['allows_half_day'],
            $shape['allows_negative_balance'],
            LeaveDays::fromStored($shape['annual_entitlement']),
            $shape['max_consecutive_days'],
        );
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('leave_types');
    }
}
