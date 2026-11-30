<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeave;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeave;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeave;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeave;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeaveHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;

/**
 * The decision tests' world (T-044 plan steps 14, 15, 16, 17): the request
 * world of {@see LeaveRequestWorld} plus two approvers at the employee's branch,
 * a funded balance of ten days on both types, and one call per decision.
 *
 * A request is made through the real `RequestLeave` handler, so its hold and
 * its balance row are the ones production writes; a state a handler cannot reach
 * (a rejected request, a started one) is moved to by fixture in the test that
 * needs it.
 */
final class LeaveDecisionWorld
{
    /**
     * @param  array<string, mixed>  $type  overrides of the working-day type
     * @return array{branch: string, employee: string, manager: string, type: string, calendar: string, shift: string, approver: string, other: string}
     */
    public static function make(array $type = []): array
    {
        $w = LeaveRequestWorld::make($type);
        $tag = uniqid();

        $w['approver'] = LeaveSeed::actor('dc-approver'.$tag, [LeavePermissions::APPROVE], $w['branch']);
        $w['other'] = LeaveSeed::actor('dc-other'.$tag, [LeavePermissions::APPROVE], $w['branch']);

        if ((bool) ($type['requires_balance'] ?? true)) {
            LeaveRequestWorld::fund($w['employee'], $w['type'], '10.0000');
        }

        LeaveRequestWorld::fund($w['employee'], $w['calendar'], '10.0000');

        return $w;
    }

    /**
     * A pending request through the handler: the Monday to Wednesday of 2026-12-07, three rostered days, unless overridden.
     *
     * @param  array<string, string>  $w
     * @param  array<string, mixed>  $over
     */
    public static function pending(array $w, array $over = [], ?string $actor = null): string
    {
        return LeaveRequestWorld::request($w, array_merge(['from_date' => LeaveRequestWorld::MONDAY, 'to_date' => '2026-12-09'], $over), $actor)->id;
    }

    /**
     * @param  array<string, string>  $w
     */
    public static function approve(string $id, array $w, ?string $actor = null, ?string $branch = null): void
    {
        app(ApproveLeaveHandler::class)->handle(new ApproveLeave($id, $branch ?? $w['branch'], $actor ?? $w['approver']));
    }

    /**
     * @param  array<string, string>  $w
     */
    public static function reject(string $id, array $w, string $note = 'Not this week.', ?string $actor = null, ?string $branch = null): void
    {
        app(RejectLeaveHandler::class)->handle(new RejectLeave($id, $branch ?? $w['branch'], $note, $actor ?? $w['approver']));
    }

    /**
     * @param  array<string, string>  $w
     */
    public static function cancel(string $id, array $w, mixed $note = null, ?string $actor = null, ?string $branch = null): void
    {
        app(CancelLeaveHandler::class)->handle(new CancelLeave($id, $branch ?? $w['branch'], $note, $actor ?? $w['employee']));
    }

    /**
     * @param  array<string, string>  $w
     */
    public static function revoke(string $id, array $w, string $note = 'Cover is needed.', ?string $actor = null, ?string $branch = null): void
    {
        app(RevokeLeaveHandler::class)->handle(new RevokeLeave($id, $branch ?? $w['branch'], $note, $actor ?? $w['approver']));
    }

    /**
     * The five stored figures of the world's working-day type for the employee, as floats.
     *
     * @param  array<string, string>  $w
     * @return array{entitled: float, adjusted: float, taken: float, pending: float, available: float}
     */
    public static function figures(array $w, ?string $type = null): array
    {
        return LeaveRequestWorld::figures($w['employee'], $type ?? $w['type']) ?? ['entitled' => 0.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 0.0, 'available' => 0.0];
    }

    /**
     * Move a request to a status by fixture, leaving its ledger and balance alone.
     *
     * @return array<string, mixed>
     */
    public static function row(string $id): array
    {
        return (array) LeaveSeed::row('leave_requests', $id);
    }

    /**
     * The kinds of a request's ledger entries, in the order written.
     *
     * @return list<string>
     */
    public static function kinds(string $id): array
    {
        return array_values(LeaveSeed::connection()->table('leave_ledger_entries')->where('request_id', $id)->orderBy('created_at')->orderBy('id')->pluck('kind')->all());
    }
}
