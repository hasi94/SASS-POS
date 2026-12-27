<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\PunchType;

/**
 * One item of a correction (T-041 AC-47): an add of a punch of a type at an
 * instant, or a void of a stored punch by its id.
 *
 * Built only by {@see CorrectionChanges::parse()} (or the two named
 * constructors), so an add always carries a type and an instant and a void
 * always carries a record id.
 */
final readonly class CorrectionChange
{
    private function __construct(
        public ?PunchType $type,
        public ?int $at,
        public ?string $recordId,
    ) {}

    /** An add of a punch; `$at` is epoch milliseconds (UTC). */
    public static function add(PunchType $type, int $at): self
    {
        return new self($type, $at, null);
    }

    /** A void of the stored punch with this id. */
    public static function void(string $recordId): self
    {
        return new self(null, null, $recordId);
    }

    public function isAdd(): bool
    {
        return $this->type !== null;
    }
}
