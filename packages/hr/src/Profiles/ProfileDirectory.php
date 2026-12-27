<?php

declare(strict_types=1);

namespace Flexipos\Hr\Profiles;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Access\EmployeeIdentity;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;

/**
 * The directory shape of a profile and the page that lists it (T-038
 * AC-50, AC-54, D-13).
 *
 * **The 13 directory fields and nothing else**: `employee_id`, the code, the
 * three names and the status (access's, through {@see EmployeeIdentity}),
 * then the directory columns of the profile. No sensitive key appears, not
 * even as null, and no internal one; the profile columns are selected from
 * {@see ProfileFields::DIRECTORY} and never `*`.
 *
 * One paging routine for the profile list and the direct-reports list, so
 * the two cannot disagree about order, keyset or the cursor.
 */
final class ProfileDirectory
{
    /**
     * One page: the live employees among `$candidates`, by `code, id`, each
     * with the profile's directory columns.
     *
     * @param  list<string>  $candidates  employee ids of the profiles that passed the HR filters
     * @param  list<string>|null  $after  the decoded cursor: code and id of the previous page's last row
     */
    public static function page(
        EmployeeIdentities $employees,
        ProfileRows $profiles,
        array $candidates,
        ?string $status,
        ?string $name,
        ?array $after,
        int $size,
        string $list,
    ): Page {
        $identities = $employees->pageAmong($candidates, $status, $name, $after[0] ?? null, $after[1] ?? null, $size + 1);

        $hasMore = count($identities) > $size;
        $identities = array_slice($identities, 0, $size);

        $rows = $profiles->manyUnlocked(
            array_map(static fn (EmployeeIdentity $identity): string => $identity->id, $identities),
            ProfileFields::DIRECTORY,
        );

        $items = [];

        foreach ($identities as $identity) {
            if (isset($rows[$identity->id])) {
                $items[] = self::item($identity, $rows[$identity->id]);
            }
        }

        $last = $identities === [] ? null : $identities[count($identities) - 1];

        return new Page(
            $items,
            $hasMore && $last !== null ? Cursor::encode($list, [$last->code, $last->id]) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(EmployeeIdentity $identity, object $profile): array
    {
        $directory = ProfileRows::directory($profile);

        return [
            'employee_id' => $identity->id,
            'code' => $identity->code,
            'first_name' => $identity->firstName,
            'last_name' => $identity->lastName,
            'display_name' => $identity->displayName,
            'status' => $identity->status,
        ] + $directory;
    }
}
