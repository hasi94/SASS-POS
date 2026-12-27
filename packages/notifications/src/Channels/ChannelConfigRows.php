<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Channels;

use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `channel_configs` table (T-040 plan Ruling 6;
 * the `AccountRows` shape).
 *
 * **The construction that makes the locked-read rule checkable.** A write
 * handler never builds a query on `channel_configs` itself: it calls a method
 * here, and **the method's name states its lock mode**. `forUpdate`,
 * `byPairForUpdate` and `activeHolderForUpdate` are the locking reads of the
 * write path; the `*Unlocked` methods belong to the read slices.
 *
 * **InnoDB, stated honestly.** `byPairForUpdate` and `activeHolderForUpdate`
 * read a range that is usually empty, and a locking read of an empty range
 * takes only a gap lock. Two concurrent creators can therefore both pass
 * the pre-check. Nothing here relies on the pre-check for correctness: the
 * unique indexes on `(channel, provider)` and on the generated
 * `active_channel` are the backstop, the loser's insert or update fails, and
 * the handler maps that to the same refusal after re-reading the holder
 * **under a lock** (a plain read under REPEATABLE READ would still see the
 * snapshot from before the winner committed). Gap locks taken by the two
 * pre-checks may deadlock the pair; `transaction(..., attempts: 2)` retries
 * the loser, and the retry finds the winner. Not verified here (no engine).
 *
 * **Not final, on purpose**: a test replaces a pre-check with a blind one to
 * prove that the unique-index backstops catch what a racing pre-check would
 * miss, because the stand-in has no second connection to race with.
 */
class ChannelConfigRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /**
     * The target of a write, `FOR UPDATE`.
     */
    public function forUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * The config holding this (channel, provider), `FOR UPDATE`: the pre-check
     * of a create, and its re-read after a unique violation.
     */
    public function byPairForUpdate(string $channel, string $provider): ?object
    {
        return $this->query()->where('channel', $channel)->where('provider', $provider)->lockForUpdate()->first();
    }

    /**
     * The config that is active for a channel, `FOR UPDATE`, optionally not
     * counting one row (the one being activated).
     */
    public function activeHolderForUpdate(string $channel, ?string $exceptId = null): ?object
    {
        $query = $this->query()->where('channel', $channel)->where('is_active', true);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return $query->lockForUpdate()->first();
    }

    // -- Writes -----------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(array $row): void
    {
        $this->query()->insert($row);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(string $id, array $values): void
    {
        $this->query()->where('id', $id)->update($values);
    }

    public function delete(string $id): void
    {
        $this->query()->where('id', $id)->delete();
    }

    /**
     * A settings object as stored: always a JSON object, so `{}` does not
     * come back as the list `[]`.
     *
     * @param  array<string, mixed>|null  $settings
     */
    public static function encodeSettings(?array $settings): ?string
    {
        if ($settings === null) {
            return null;
        }

        return json_encode($settings === [] ? new \stdClass : $settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // -- Plain reads: the read slices -------------------------------------

    public function findUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * The config that is active for a channel, **not locked**: the request
     * path's advisory check (AC-24, plan Ruling 6). The attempt re-reads it
     * under a lock and that read decides.
     */
    public function activeForChannelUnlocked(string $channel): ?object
    {
        return $this->query()->where('channel', $channel)->where('is_active', true)->first();
    }

    /**
     * One keyset page ordered by (channel, provider).
     *
     * @param  array{channel?: string, is_active?: bool}  $filters
     * @param  array{0: string, 1: string}|null  $after
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?array $after): array
    {
        $query = $this->query();

        if (isset($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }

        if (isset($filters['is_active'])) {
            $query->where('is_active', $filters['is_active']);
        }

        if ($after !== null) {
            [$channel, $provider] = $after;

            $query->where(static function (Builder $nested) use ($channel, $provider): void {
                $nested->where('channel', '>', $channel)
                    ->orWhere(static function (Builder $same) use ($channel, $provider): void {
                        $same->where('channel', $channel)->where('provider', '>', $provider);
                    });
            });
        }

        return $query->orderBy('channel')->orderBy('provider')->limit($limit)->get()->all();
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('channel_configs');
    }
}
