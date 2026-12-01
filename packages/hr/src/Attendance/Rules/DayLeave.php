<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use LogicException;

/**
 * The approved leave of one employee and one business date, as the figures need
 * it (T-045 plan Ruling 3, AC-10, AC-12, AC-15, AC-22, D-3, D-4, D-8).
 *
 * Built from the shares of every **approved** request that counts the date.
 * Pending, rejected and cancelled requests are never handed in, so they cannot
 * count. Pure, in integer half days: `paidHalves` and `unpaidHalves` are the
 * sums by the paid flag of the leave type, with no cap (a fixture that stores
 * more than a day is reported as the sum).
 *
 * - **Whole day**: two halves or more, whether one request or a morning and an
 *   afternoon together.
 * - **Link**: the share with the most halves, the lowest request id on a tie
 *   (a plain string comparison), whatever the order given and whatever the
 *   period or the paid flag. A pointer for convenience; the sums are the facts.
 * - **Excused side**: leave excuses its own side of the day. A morning half
 *   excuses lateness, an afternoon half excuses early leave, a whole day both.
 *
 * A share of one half with no side cannot be stored, so it is refused with a
 * `LogicException`: nothing here guesses a side.
 */
final readonly class DayLeave
{
    public int $paidHalves;

    public int $unpaidHalves;

    private ?string $link;

    private bool $morning;

    private bool $afternoon;

    /**
     * @param  list<LeaveShare>  $shares
     *
     * @throws LogicException a share has no request, no halves, or one half with no valid side
     */
    public function __construct(array $shares)
    {
        $paid = 0;
        $unpaid = 0;
        $link = null;
        $most = 0;
        $morning = false;
        $afternoon = false;

        foreach ($shares as $share) {
            if ($share->requestId === '' || $share->halves < 1) {
                throw new LogicException('A leave share needs a request and at least one half day.');
            }

            if ($share->period !== null && $share->period !== 'morning' && $share->period !== 'afternoon') {
                throw new LogicException('A leave share names a side of the day that is not morning or afternoon.');
            }

            if ($share->halves === 1 && $share->period === null) {
                throw new LogicException('A half day of leave has no side of the day.');
            }

            if ($share->isPaid) {
                $paid += $share->halves;
            } else {
                $unpaid += $share->halves;
            }

            if ($link === null || $share->halves > $most || ($share->halves === $most && strcmp($share->requestId, $link) < 0)) {
                $most = $share->halves;
                $link = $share->requestId;
            }

            if ($share->halves === 1) {
                $morning = $morning || $share->period === 'morning';
                $afternoon = $afternoon || $share->period === 'afternoon';
            }
        }

        $this->paidHalves = $paid;
        $this->unpaidHalves = $unpaid;
        $this->link = $link;
        $this->morning = $morning;
        $this->afternoon = $afternoon;
    }

    /**
     * @param  list<LeaveShare>  $shares
     */
    public static function of(array $shares): self
    {
        return new self($shares);
    }

    /** No approved leave: the same as `of([])`. */
    public static function none(): self
    {
        return new self([]);
    }

    public function totalHalves(): int
    {
        return $this->paidHalves + $this->unpaidHalves;
    }

    public function hasLeave(): bool
    {
        return $this->totalHalves() > 0;
    }

    /** A whole day of leave or more: one request of 1.0, or two halves together. */
    public function isWholeDay(): bool
    {
        return $this->totalHalves() >= 2;
    }

    /** The request the day shows, or null when there is no leave. */
    public function linkRequestId(): ?string
    {
        return $this->link;
    }

    /** Lateness is excused on a whole day or when a morning half is taken. */
    public function excusesLate(): bool
    {
        return $this->isWholeDay() || $this->morning;
    }

    /** Early leave is excused on a whole day or when an afternoon half is taken. */
    public function excusesEarly(): bool
    {
        return $this->isWholeDay() || $this->afternoon;
    }
}
