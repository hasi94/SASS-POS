<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `notification_templates` table (T-040 plan
 * Ruling 6; the `ChannelConfigRows` shape): the method's name states its lock
 * mode, and the class is not final so a test can replace a pre-check with a
 * blind one and prove the unique index on (key, channel, locale) catches what
 * a racing pre-check would miss.
 *
 * `byKeyForUpdate` reads a range that is usually empty, which takes only a
 * gap lock on InnoDB: the pre-check is advisory, the unique index is the
 * backstop, and the handler re-reads the holder under a lock after a
 * violation. Not verified here (no engine).
 */
class TemplateRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    public function forUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    public function byKeyForUpdate(string $key, string $channel, string $locale): ?object
    {
        return $this->query()->where('key', $key)->where('channel', $channel)->where('locale', $locale)->lockForUpdate()->first();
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

    /**
     * A variables map as stored: always a JSON object, so an empty map does
     * not come back as the list `[]`.
     *
     * @param  array<string, mixed>  $variables
     */
    public static function encodeVariables(array $variables): string
    {
        return json_encode($variables === [] ? new \stdClass : $variables, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // -- Plain reads: the read slices -------------------------------------

    public function findUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * The template for an exact (key, channel, locale), **not locked**: the
     * request path reads it once to render a snapshot, and a template edited a
     * moment later changes nothing about a message already stored (AC-47).
     */
    public function byKeyUnlocked(string $key, string $channel, string $locale): ?object
    {
        return $this->query()->where('key', $key)->where('channel', $channel)->where('locale', $locale)->first();
    }

    /**
     * One keyset page ordered by (key, channel, locale).
     *
     * `$filters['key']` is a prefix, matched literally: the characters LIKE
     * treats as wildcards are escaped with `!`, which a template key can never
     * contain.
     *
     * @param  array{key?: string, channel?: string, locale?: string, is_active?: bool}  $filters
     * @param  array{0: string, 1: string, 2: string}|null  $after
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?array $after): array
    {
        $query = $this->query();

        if (isset($filters['key'])) {
            $column = $query->getGrammar()->wrap('key');
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['key']);

            $query->whereRaw("{$column} like ? escape '!'", [$escaped.'%']);
        }

        if (isset($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }

        if (isset($filters['locale'])) {
            $query->where('locale', $filters['locale']);
        }

        if (isset($filters['is_active'])) {
            $query->where('is_active', $filters['is_active']);
        }

        if ($after !== null) {
            [$key, $channel, $locale] = $after;

            $query->where(static function (Builder $nested) use ($key, $channel, $locale): void {
                $nested->where('key', '>', $key)
                    ->orWhere(static function (Builder $sameKey) use ($key, $channel, $locale): void {
                        $sameKey->where('key', $key)->where(static function (Builder $inner) use ($channel, $locale): void {
                            $inner->where('channel', '>', $channel)
                                ->orWhere(static function (Builder $sameChannel) use ($channel, $locale): void {
                                    $sameChannel->where('channel', $channel)->where('locale', '>', $locale);
                                });
                        });
                    });
            });
        }

        return $query->orderBy('key')->orderBy('channel')->orderBy('locale')->limit($limit)->get()->all();
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('notification_templates');
    }
}
