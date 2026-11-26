<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Consent;

use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `notification_consents` table (T-040 plan
 * Ruling 6; the `ChannelConfigRows` shape): the method's name states its lock
 * mode, and the class is not final so a test can blind a pre-check and prove
 * the unique index on (customer, channel, category) catches what a racing
 * pre-check would miss (AC-61).
 *
 * `byTripleForUpdate` reads a range that is empty the first time a triple is
 * recorded, which takes only a gap lock on InnoDB: two staff recording the
 * same triple at once can both pass it. The unique index is the backstop; the
 * loser's insert fails, and the handler re-reads the row under a lock and
 * updates it. Not verified here (no engine).
 */
class ConsentRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    public function byTripleForUpdate(string $customerId, string $channel, string $category): ?object
    {
        return $this->query()
            ->where('customer_id', $customerId)
            ->where('channel', $channel)
            ->where('category', $category)
            ->lockForUpdate()
            ->first();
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

    // -- Plain reads --------------------------------------------------------

    /**
     * What is recorded for a triple, or null when nothing is. Not locked: at
     * request time it is advisory, and at the attempt it runs after the
     * delivery's own row lock is held, which is the lock that decides (AC-65).
     */
    public function statusUnlocked(string $customerId, string $channel, string $category): ?ConsentStatus
    {
        $status = $this->query()
            ->where('customer_id', $customerId)
            ->where('channel', $channel)
            ->where('category', $category)
            ->value('status');

        if (! is_string($status)) {
            return null;
        }

        // A stored status this version does not know fails closed: it is read as an
        // opt-out, never as "no row" (which a transactional send would pass).
        return ConsentStatus::tryFrom($status) ?? ConsentStatus::OptedOut;
    }

    /**
     * One keyset page of a customer's consents, ordered by (channel,
     * category).
     *
     * @param  array{0: string, 1: string}|null  $after
     * @return list<object>
     */
    public function pageUnlocked(string $customerId, int $limit, ?array $after): array
    {
        $query = $this->query()->where('customer_id', $customerId);

        if ($after !== null) {
            [$channel, $category] = $after;

            $query->where(static function (Builder $nested) use ($channel, $category): void {
                $nested->where('channel', '>', $channel)
                    ->orWhere(static function (Builder $same) use ($channel, $category): void {
                        $same->where('channel', $channel)->where('category', '>', $category);
                    });
            });
        }

        return $query->orderBy('channel')->orderBy('category')->limit($limit)->get()->all();
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('notification_consents');
    }
}
