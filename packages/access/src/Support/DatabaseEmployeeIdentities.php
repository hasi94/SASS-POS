<?php

declare(strict_types=1);

namespace Flexipos\Access\Support;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Access\EmployeeIdentity;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use LogicException;

/**
 * {@see EmployeeIdentities} over the tenant database (T-038 plan Ruling 3,
 * step 14, D-44).
 *
 * **Every statement naming `employees` during an HR operation is issued
 * here or by {@see DatabaseEmployeeDirectory}**, so its innermost
 * `Flexipos\` frame is an access class. That is the attribution AC-101
 * relies on; HR has no allow-list of its own.
 *
 * **"Live" is the one definition** every access read uses: a row that
 * exists and is not soft-deleted. Status is never consulted.
 *
 * **A page among many candidates is exact and never builds a huge `IN`.**
 * The candidates are split into chunks of {@see self::CHUNK} ids, each chunk
 * runs the same ordered, limited query, and the winners of every chunk (the
 * global top `$limit` is inside the union of each chunk's top `$limit`) go
 * round again until one chunk is left. **The merge is done by the database,
 * never by a PHP sort**: `employees.code` takes the engine's collation, and
 * a PHP comparison would order mixed-case codes differently from the keyset
 * predicate that continues the page. To guarantee every round shrinks, the
 * limit is at most half a chunk.
 *
 * Employee rows are read for identity columns only: no PIN, user link or
 * permission version ever leaves this class.
 */
final class DatabaseEmployeeIdentities implements EmployeeIdentities
{
    /** Ids per statement, well under any engine's placeholder limit. */
    public const CHUNK = 500;

    private const COLUMNS = ['id', 'code', 'first_name', 'last_name', 'display_name', 'status'];

    /**
     * @param  int  $chunk  ids per statement; tests lower it to force the merge
     */
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly int $chunk = self::CHUNK,
    ) {
        if ($chunk < 2) {
            throw new InvalidArgumentException('The chunk must hold at least two ids.');
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, EmployeeIdentity>
     */
    public function identitiesOf(array $ids): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), $this->chunk) as $part) {
            $rows = $this->tenant->get()->table('employees')
                ->select(self::COLUMNS)
                ->whereIn('id', $part)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $identity = self::identity($row);
                $found[$identity->id] = $identity;
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $among
     * @return list<EmployeeIdentity>
     */
    public function pageAmong(
        array $among,
        ?string $status,
        ?string $nameContains,
        ?string $afterCode,
        ?string $afterId,
        int $limit,
    ): array {
        if ($limit < 1 || $limit > intdiv($this->chunk, 2)) {
            throw new InvalidArgumentException('The limit must be from 1 to half the chunk ('.intdiv($this->chunk, 2).').');
        }

        if (($afterCode === null) !== ($afterId === null)) {
            throw new InvalidArgumentException('The keyset position is both the code and the id, or neither.');
        }

        $among = array_values(array_unique($among));

        while (count($among) > $this->chunk) {
            $winners = [];

            foreach (array_chunk($among, $this->chunk) as $part) {
                foreach ($this->pageOfChunk($part, $status, $nameContains, $afterCode, $afterId, $limit) as $identity) {
                    $winners[] = $identity->id;
                }
            }

            $among = $winners;
        }

        return $among === []
            ? []
            : $this->pageOfChunk($among, $status, $nameContains, $afterCode, $afterId, $limit);
    }

    /**
     * @return list<string>
     */
    public function statuses(): array
    {
        return EmployeeStatus::STATUSES;
    }

    public function holdLive(string $id): bool
    {
        $connection = $this->tenant->get();

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('holdLive takes a lock and needs the caller\'s transaction.');
        }

        return $connection->table('employees')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->sharedLock()
            ->value('id') !== null;
    }

    /**
     * One chunk's ordered, limited page.
     *
     * @param  list<string>  $ids
     * @return list<EmployeeIdentity>
     */
    private function pageOfChunk(
        array $ids,
        ?string $status,
        ?string $nameContains,
        ?string $afterCode,
        ?string $afterId,
        int $limit,
    ): array {
        $query = $this->tenant->get()->table('employees')
            ->select(self::COLUMNS)
            ->whereIn('id', $ids)
            ->whereNull('deleted_at');

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($nameContains !== null && $nameContains !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($nameContains)).'%';

            $query->where(static function (Builder $match) use ($like): void {
                foreach (['display_name', 'first_name', 'last_name', 'code'] as $column) {
                    $match->orWhereRaw("lower({$column}) like ? escape '!'", [$like]);
                }
            });
        }

        if ($afterCode !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterCode, $afterId): void {
                $keyset->where('code', '>', $afterCode)
                    ->orWhere(static function (Builder $tie) use ($afterCode, $afterId): void {
                        $tie->where('code', $afterCode)->where('id', '>', $afterId);
                    });
            });
        }

        $identities = [];

        foreach ($query->orderBy('code')->orderBy('id')->limit($limit)->get() as $row) {
            $identities[] = self::identity($row);
        }

        return $identities;
    }

    private static function identity(object $row): EmployeeIdentity
    {
        /** @var object{id: string, code: string, first_name: string, last_name: ?string, display_name: string, status: string} $row */
        return new EmployeeIdentity(
            (string) $row->id,
            (string) $row->code,
            (string) $row->first_name,
            $row->last_name === null || $row->last_name === '' ? null : (string) $row->last_name,
            (string) $row->display_name,
            (string) $row->status,
        );
    }
}
