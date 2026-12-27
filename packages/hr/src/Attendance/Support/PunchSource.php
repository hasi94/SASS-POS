<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * Where a punch came from (T-041 D-4, AC-30).
 *
 * A caller may send only `pos_terminal`, `web` and `mobile`. `manual` is
 * written only by an approved correction and `system` only by the automatic
 * close of a stale session, so a caller can never label a punch as either (that
 * would bypass the correction rule). `biometric` and `import` are reserved for
 * the device-feed follow-up and are **not cases**: nothing builds them and
 * nothing accepts them.
 */
enum PunchSource: string
{
    case PosTerminal = 'pos_terminal';
    case Web = 'web';
    case Mobile = 'mobile';
    case Manual = 'manual';
    case System = 'system';

    /**
     * The values a caller may send.
     *
     * @return list<self>
     */
    public static function callerValues(): array
    {
        return [self::PosTerminal, self::Web, self::Mobile];
    }

    public function isCallerValue(): bool
    {
        return in_array($this, self::callerValues(), true);
    }
}
