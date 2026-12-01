<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;

/**
 * One punch as the pure rules see it (T-041 plan Ruling 8): a type, an instant
 * in epoch milliseconds (UTC), the branch it was recorded at, where it came
 * from, and its id when it has been stored.
 *
 * No behaviour but the **sort order** every rule shares: by instant, then by
 * the tie rank of {@see PunchType::rank()} (AC-35). The rules are given
 * *effective* punches only (those with no void row); deciding what is
 * effective is the gateway's job, not theirs.
 */
final readonly class Punch
{
    public function __construct(
        public PunchType $type,
        public int $at,
        public string $branchId,
        public PunchSource $source = PunchSource::Web,
        public ?string $id = null,
    ) {}

    /**
     * Negative when `$a` sorts first, zero when they sort together.
     */
    public static function compare(self $a, self $b): int
    {
        return [$a->at, $a->type->rank()] <=> [$b->at, $b->type->rank()];
    }

    /**
     * The punches in sort order. Stable: punches that sort together keep the
     * order they were given in.
     *
     * @param  list<self>  $punches
     * @return list<self>
     */
    public static function sorted(array $punches): array
    {
        usort($punches, self::compare(...));

        return $punches;
    }
}
