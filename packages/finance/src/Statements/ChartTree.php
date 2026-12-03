<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Brick\Math\BigDecimal;
use RuntimeException;

/**
 * The chart as it stands now, as a depth-first tree with subtotals (T-049
 * AC-13, AC-15, AC-36, D-15, Ruling 5).
 *
 * Pure: it names no table and reads nothing. Siblings are ordered by `code`
 * then `id` as plain byte strings (`strcmp`, never `<=>`, which would compare
 * two numeric-looking codes as numbers); `sort_order` is not used. An account
 * whose `parent_id` names no row in the read is a root, so a corrupt chart
 * never drops a line.
 *
 * **A section** is a predicate on the account (see {@see Sections}) plus the
 * figures the journal returned for it. A postable account is shown when it is
 * in the section and not all zero, or when `include_zero` admits it. A header
 * is shown in a section when a descendant is shown there, and its figure is
 * the exact sum of every account beneath it **in that section** (a zero
 * account adds zero, so it equals the sum of the shown ones) plus its own
 * lines if a corrupt header carries any. A section's total is the sum of its
 * top-level rows.
 */
final class ChartTree
{
    /** @var array<string, ChartAccount> */
    private array $byId = [];

    /** @var array<string, list<string>> parent id => child ids, in order */
    private array $children = [];

    /** @var list<string> */
    private array $roots = [];

    /**
     * @param  list<ChartAccount>  $accounts
     */
    public function __construct(array $accounts)
    {
        foreach ($accounts as $account) {
            $this->byId[$account->id] = $account;
        }

        foreach ($this->sorted($accounts) as $account) {
            if ($account->parentId !== null && isset($this->byId[$account->parentId])) {
                $this->children[$account->parentId][] = $account->id;
            } else {
                $this->roots[] = $account->id;
            }
        }

        $this->requireReachable();
    }

    public function account(string $id): ?ChartAccount
    {
        return $this->byId[$id] ?? null;
    }

    /**
     * Every account, parents before children, siblings by code then id.
     *
     * @return list<ChartAccount>
     */
    public function depthFirst(): array
    {
        $ordered = [];

        foreach ($this->roots as $id) {
            $this->visit($id, $ordered);
        }

        return $ordered;
    }

    /**
     * Every account ordered by code then id, flat (the trial balance's order).
     *
     * @return list<ChartAccount>
     */
    public function byCode(): array
    {
        return $this->sorted(array_values($this->byId));
    }

    /**
     * An account the journal returned must exist in the chart read: accounts
     * are never hard-deleted and a line's account id is a foreign key, so a
     * missing one is corrupt data, never a row to drop.
     *
     * @param  list<string>  $ids
     *
     * @throws RuntimeException
     */
    public function requireKnown(array $ids): void
    {
        foreach ($ids as $id) {
            if (! isset($this->byId[$id])) {
                throw new RuntimeException('The journal names an account that the chart read does not hold.');
            }
        }
    }

    /**
     * Whether `include_zero` admits an account whose figures are all zero: a
     * live postable account (active or not), or a deleted account the journal
     * read returned a line for (D-32). A deleted account without one never
     * appears.
     *
     * @param  array<string, mixed>  $counted  keyed by the account ids the journal statement returned
     */
    public static function admits(ChartAccount $account, bool $includeZero, array $counted): bool
    {
        if (! $includeZero) {
            return false;
        }

        return $account->deleted ? isset($counted[$account->id]) : $account->isPostable;
    }

    /**
     * One section, depth first.
     *
     * @param  callable(ChartAccount): bool  $member  whether the account's own figure belongs here
     * @param  array<string, list<BigDecimal>>  $figures  by account id, `$width` figures each; an absent id is all zeros
     * @param  callable(ChartAccount): bool  $admits  whether `include_zero` shows an all-zero account
     * @return array{rows: list<array{account: ChartAccount, figures: list<BigDecimal>}>, total: list<BigDecimal>}
     */
    public function section(callable $member, array $figures, int $width, callable $admits): array
    {
        $rows = [];
        $total = Figures::zeros($width);

        foreach ($this->roots as $id) {
            $walked = $this->walk($id, $member, $figures, $width, $admits);

            if ($walked !== null) {
                $rows = array_merge($rows, $walked['rows']);
                $total = Figures::add($total, $walked['figures']);
            }
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @param  callable(ChartAccount): bool  $member
     * @param  array<string, list<BigDecimal>>  $figures
     * @param  callable(ChartAccount): bool  $admits
     * @return array{rows: list<array{account: ChartAccount, figures: list<BigDecimal>}>, figures: list<BigDecimal>}|null
     */
    private function walk(string $id, callable $member, array $figures, int $width, callable $admits): ?array
    {
        $account = $this->byId[$id];
        $inSection = $member($account);
        $own = $inSection ? ($figures[$id] ?? Figures::zeros($width)) : Figures::zeros($width);

        $sub = $own;
        $below = [];
        $anyBelow = false;

        foreach ($this->children[$id] ?? [] as $childId) {
            $child = $this->walk($childId, $member, $figures, $width, $admits);

            if ($child === null) {
                continue;
            }

            $anyBelow = true;
            $below = array_merge($below, $child['rows']);
            $sub = Figures::add($sub, $child['figures']);
        }

        $ownShown = $inSection && (! Figures::allZero($own) || $admits($account));

        if (! $anyBelow && ! $ownShown) {
            return null;
        }

        return [
            'rows' => array_merge([['account' => $account, 'figures' => $sub]], $below),
            'figures' => $sub,
        ];
    }

    /**
     * Every account must hang from a root. One that does not sits on a parent
     * cycle (an account its own ancestor), which the walk would silently drop
     * from every figure, so it is corrupt data and never a row to omit.
     *
     * @throws RuntimeException naming the account ids, never a name or a code
     */
    private function requireReachable(): void
    {
        $seen = [];
        $pending = $this->roots;

        while ($pending !== []) {
            $id = array_pop($pending);

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            foreach ($this->children[$id] ?? [] as $childId) {
                $pending[] = $childId;
            }
        }

        $lost = array_values(array_diff(array_keys($this->byId), array_keys($seen)));

        if ($lost !== []) {
            sort($lost, SORT_STRING);

            throw new RuntimeException(
                'The chart has accounts on a parent cycle: '.implode(', ', array_slice($lost, 0, 20)).(count($lost) > 20 ? ' and '.(count($lost) - 20).' more' : '').'.'
            );
        }
    }

    /**
     * @param  list<ChartAccount>  $ordered
     */
    private function visit(string $id, array &$ordered): void
    {
        $ordered[] = $this->byId[$id];

        foreach ($this->children[$id] ?? [] as $childId) {
            $this->visit($childId, $ordered);
        }
    }

    /**
     * @param  list<ChartAccount>  $accounts
     * @return list<ChartAccount>
     */
    private function sorted(array $accounts): array
    {
        usort($accounts, static function (ChartAccount $a, ChartAccount $b): int {
            $byCode = strcmp($a->code, $b->code);

            return $byCode !== 0 ? $byCode : strcmp($a->id, $b->id);
        });

        return $accounts;
    }
}
