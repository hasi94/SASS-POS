<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

/**
 * The only builder of a structure audit row's `before` and `after` (T-048 AC-67,
 * plan Ruling 10, source rule (h)).
 *
 * **No amount, no percent and no description ever reaches an audit row.** An
 * update names which fields changed (`description` by name, never its value); a
 * line replacement carries the line count and the ids of the components added,
 * removed and changed (sorted), never a value.
 */
final class StructureAudit
{
    /**
     * @return array{code: string, name: string}
     */
    public static function created(string $code, string $name): array
    {
        return ['code' => $code, 'name' => $name];
    }

    /**
     * The name before the update, when the name changed; null otherwise.
     *
     * @return array{name: string}|null
     */
    public static function updatedBefore(?string $oldName): ?array
    {
        return $oldName === null ? null : ['name' => $oldName];
    }

    /**
     * @param  list<string>  $changedFields  field names only, in the order name, description
     * @return array{code: string, name: string, changed_fields: list<string>}
     */
    public static function updatedAfter(string $code, string $name, array $changedFields): array
    {
        return ['code' => $code, 'name' => $name, 'changed_fields' => $changedFields];
    }

    /**
     * @return array{code: string, is_active: bool}
     */
    public static function state(string $code, bool $isActive): array
    {
        return ['code' => $code, 'is_active' => $isActive];
    }

    /**
     * @return array{code: string}
     */
    public static function deleted(string $code): array
    {
        return ['code' => $code];
    }

    /**
     * @param  list<string>  $componentsAdded  component ids
     * @param  list<string>  $componentsRemoved  component ids
     * @param  list<string>  $componentsChanged  component ids
     * @return array{code: string, line_count: int, components_added: list<string>, components_removed: list<string>, components_changed: list<string>}
     */
    public static function linesReplaced(string $code, int $lineCount, array $componentsAdded, array $componentsRemoved, array $componentsChanged): array
    {
        sort($componentsAdded, SORT_STRING);
        sort($componentsRemoved, SORT_STRING);
        sort($componentsChanged, SORT_STRING);

        return [
            'code' => $code,
            'line_count' => $lineCount,
            'components_added' => $componentsAdded,
            'components_removed' => $componentsRemoved,
            'components_changed' => $componentsChanged,
        ];
    }

    /**
     * @return array{code: string, name: string, source_structure_id: string, line_count: int}
     */
    public static function cloned(string $code, string $name, string $sourceStructureId, int $lineCount): array
    {
        return ['code' => $code, 'name' => $name, 'source_structure_id' => $sourceStructureId, 'line_count' => $lineCount];
    }

    private function __construct() {}
}
