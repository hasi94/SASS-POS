<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * Which status moves a delivery may make (T-040 Ruling 9; AC-70, D-19).
 *
 * **Pure: the allowed moves and nothing else.** It reads no row and writes
 * none; `DeliveryWriter`, the one class that updates `deliveries.status`,
 * asks it before every move, and an illegal one throws `invalid_transition`
 * with nothing written.
 *
 * The moves, exactly as AC-70 lists them:
 *
 * - `queued` to `sent`, `failed`, `suppressed`, and, for an in-app delivery
 *   only, `delivered`;
 * - `sent` to `delivered` or `bounced`;
 * - `failed` to `queued`, by a manual retry only.
 *
 * `suppressed`, `delivered` and `bounced` are terminal. `sent` never moves
 * back, and a status never "moves" to itself: a transient failure keeps a
 * delivery `queued` by not moving it at all.
 */
final class DeliveryStateMachine
{
    /**
     * The allowed (from, to) pairs, by status value.
     *
     * @var array<string, list<string>>
     */
    private const MOVES = [
        'queued' => ['sent', 'failed', 'suppressed', 'delivered'],
        'sent' => ['delivered', 'bounced'],
        'failed' => ['queued'],
    ];

    /**
     * Whether the pair is a move at all, ignoring the two conditions that
     * narrow it (in-app only, manual retry only).
     */
    public static function allowed(DeliveryStatus $from, DeliveryStatus $to): bool
    {
        return in_array($to->value, self::MOVES[$from->value] ?? [], true);
    }

    /**
     * Whether nothing ever leaves this status.
     */
    public static function isTerminal(DeliveryStatus $status): bool
    {
        return ! array_key_exists($status->value, self::MOVES);
    }

    /**
     * Refuse a move that is not allowed, with both ends named.
     *
     * @param  bool  $manualRetry  true only for the retry operation, the one door from `failed` back to `queued`
     *
     * @throws NotificationRefused invalid_transition
     */
    public static function assertMove(DeliveryStatus $from, DeliveryStatus $to, Channel $channel, bool $manualRetry = false): void
    {
        $permitted = self::allowed($from, $to)
            && ($to !== DeliveryStatus::Delivered || $from !== DeliveryStatus::Queued || $channel === Channel::InApp)
            && ($from !== DeliveryStatus::Failed || $manualRetry);

        if (! $permitted) {
            throw NotificationRefused::because(
                NotificationRefusal::InvalidTransition,
                "A delivery cannot move from {$from->value} to {$to->value}.",
                null,
                ['from' => $from->value, 'to' => $to->value],
            );
        }
    }
}
