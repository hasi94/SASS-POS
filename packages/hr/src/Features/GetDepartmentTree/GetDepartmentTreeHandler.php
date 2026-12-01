<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetDepartmentTree;

use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;

/**
 * The whole live department tree in ONE statement (T-038 plan step 12,
 * AC-27).
 *
 * Rows arrive ordered by `code, id`, and nesting is done in memory, so the
 * query count is constant whatever the number of departments, and the
 * result's size is bounded by the 10-level limit on depth. Each node is the
 * list's fields plus `children` and `orphaned`.
 *
 * **A live department whose parent is not live** (the parent is soft-deleted
 * or absent; a delete refuses that case, so only a forced fixture or a
 * defect produces it) is returned at the top level with `orphaned = true`
 * and its own subtree, never dropped.
 */
final class GetDepartmentTreeHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly DepartmentRows $rows,
    ) {}

    /**
     * @return list<array<string, mixed>>
     *
     * @throws HrRefused
     */
    public function handle(GetDepartmentTree $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $nodes = [];
        $children = [];
        $top = [];

        foreach ($this->rows->liveAllUnlocked() as $row) {
            $id = (string) $row->id;
            $parent = $row->parent_id === null ? null : (string) $row->parent_id;
            $nodes[$id] = ['row' => $row, 'parent' => $parent];
        }

        foreach ($nodes as $id => $node) {
            if ($node['parent'] !== null && isset($nodes[$node['parent']])) {
                $children[$node['parent']][] = (string) $id;
            } else {
                $top[] = (string) $id;
            }
        }

        $build = function (string $id) use (&$build, $nodes, $children): array {
            return $this->rows->present($nodes[$id]['row']) + [
                'orphaned' => $nodes[$id]['parent'] !== null && ! isset($nodes[$nodes[$id]['parent']]),
                'children' => array_map($build, $children[$id] ?? []),
            ];
        };

        return array_map($build, $top);
    }
}
