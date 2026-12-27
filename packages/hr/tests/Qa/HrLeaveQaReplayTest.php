<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as Decide;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - event identity, idempotent replay and replay conflict (AC-41, AC-42)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The payload of the stored request, as a body.
 *
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qa44yBody(array $w, string $id, array $over = []): array
{
    return World::body($w, array_merge(['id' => $id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'reason' => 'Family visit'], $over));
}

it('sends one request ten times and leaves one request, one hold, one balance change and one audit row (AC-41)', function () {
    $w = Decide::make();
    $id = strtoupper((string) Str::ulid());
    $first = World::send(qa44yBody($w, $id), $w['employee']);
    $afterFirst = World::counts();
    $figures = Decide::figures($w);

    for ($i = 0; $i < 10; $i++) {
        $again = World::send(qa44yBody($w, $id), $w['employee']);
        expect($again->replayed)->toBeTrue()->and($again->id)->toBe($id)->and($again->days)->toBe($first->days)->and($again->status)->toBe('pending');
    }

    expect($first->replayed)->toBeFalse()->and(World::counts())->toBe($afterFirst)->and(Decide::figures($w))->toBe($figures)
        ->and(LeaveSeed::connection()->table('audit_logs')->where('action', 'leave_requested')->count())->toBe(1)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('conflicts when any single field of the payload differs, and discloses nothing of the stored request (AC-42)', function () {
    $w = Decide::make();
    $other = LeaveSeed::branch();
    $second = LeaveSeed::employee('qy-second'.uniqid());
    // Company-wide request keys, so that a payload naming another branch reaches the replay rule and is not refused first.
    LeaveSeed::grant($w['employee'], [LeavePermissions::REQUEST]);
    LeaveSeed::grant($w['manager'], [LeavePermissions::REQUEST_OTHERS]);
    $id = strtoupper((string) Str::ulid());
    World::send(qa44yBody($w, $id), $w['employee']);
    $before = World::counts();
    $stored = LeaveSeed::row('leave_requests', $id);

    $differences = [
        'type' => [['leave_type_id' => $w['calendar']], $w['employee']],
        'branch' => [['branch_id' => $other], $w['employee']],
        'from' => [['from_date' => '2026-12-08'], $w['employee']],
        'to' => [['to_date' => '2026-12-09'], $w['employee']],
        'half flag' => [['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'is_half_day' => true, 'half_day_period' => 'morning'], $w['employee']],
        'reason text' => [['reason' => 'Family visit.'], $w['employee']],
        'reason case' => [['reason' => 'family visit'], $w['employee']],
        'reason dropped' => [['reason' => null], $w['employee']],
        'employee' => [['employee_id' => $second], $w['manager']],
    ];

    foreach ($differences as $label => [$over, $actor]) {
        $body = qa44yBody($w, $id, $over);
        $refused = HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::send($body, $actor), $label);
        $surface = $refused->getMessage().json_encode($refused->context).$refused->field;

        foreach (['Family visit', '2026-12-07', $w['employee'], $w['type'], $w['branch']] as $content) {
            expect(str_contains($surface, (string) $content))->toBeFalse("{$label}: the conflict shows [{$content}]");
        }
    }

    expect(World::counts())->toBe($before)->and(LeaveSeed::row('leave_requests', $id))->toBe($stored);

    // The control: the identical payload replays.
    expect(World::send(qa44yBody($w, $id), $w['employee'])->replayed)->toBeTrue();
});

it('treats a trimmed or absent field as the same payload: padded reason, absent reason and explicit false half flag replay (AC-41)', function () {
    $w = Decide::make();
    $id = strtoupper((string) Str::ulid());
    World::send(World::body($w, ['id' => $id, 'reason' => 'Family visit']), $w['employee']);
    expect(World::send(World::body($w, ['id' => $id, 'reason' => '  Family visit  ']), $w['employee'])->replayed)->toBeTrue()
        ->and(World::send(World::body($w, ['id' => strtolower($id), 'reason' => 'Family visit', 'is_half_day' => false]), $w['employee'])->replayed)->toBeTrue();

    $noReason = strtoupper((string) Str::ulid());
    World::send(World::body($w, ['id' => $noReason, 'from_date' => '2026-12-14', 'to_date' => '2026-12-14']), $w['employee']);
    expect(World::send(World::body($w, ['id' => $noReason, 'from_date' => '2026-12-14', 'to_date' => '2026-12-14', 'reason' => null]), $w['employee'])->replayed)->toBeTrue();
    HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::send(World::body($w, ['id' => $noReason, 'from_date' => '2026-12-14', 'to_date' => '2026-12-14', 'reason' => 'now there is one']), $w['employee']));
});

it('answers the original pending result after approval, rejection, cancellation, an employee leaving and a deleted employee, writing nothing (AC-41, AC-42)', function () {
    $w = Decide::make();
    $manager = $w['manager'];
    $ids = [];

    foreach (['approved' => '2026-12-07', 'rejected' => '2026-12-08', 'cancelled' => '2026-12-09'] as $final => $date) {
        $ids[$final] = strtoupper((string) Str::ulid());
        $body = World::body($w, ['id' => $ids[$final], 'from_date' => $date, 'to_date' => $date]);
        World::send($body, $manager);

        match ($final) {
            'approved' => Decide::approve($ids[$final], $w),
            'rejected' => Decide::reject($ids[$final], $w),
            'cancelled' => Decide::cancel($ids[$final], $w, null, $manager),
        };
    }

    $before = World::counts();

    foreach ($ids as $final => $id) {
        $date = ['approved' => '2026-12-07', 'rejected' => '2026-12-08', 'cancelled' => '2026-12-09'][$final];
        $replay = World::send(World::body($w, ['id' => $id, 'from_date' => $date, 'to_date' => $date]), $manager);

        expect($replay->replayed)->toBeTrue()->and($replay->status)->toBe('pending')->and($replay->days)->toBe('1.0000')
            ->and(LeaveSeed::row('leave_requests', $id)['status'])->toBe($final);
    }

    // The employee leaves and is then deleted: the replay is detected before the standing rules.
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'terminated']);
    expect(World::send(World::body($w, ['id' => $ids['approved'], 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']), $manager)->replayed)->toBeTrue();
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => '2026-11-09 00:00:00.000']);
    expect(World::send(World::body($w, ['id' => $ids['approved'], 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']), $manager)->replayed)->toBeTrue()
        ->and(World::counts())->toBe($before);

    // A cancelled request is not resurrected by its replay: no second hold.
    expect(LeaveSeed::connection()->table('leave_ledger_entries')->where('request_id', $ids['cancelled'])->where('kind', 'hold')->count())->toBe(1);
});

it('does not reveal a stored id to a caller without the key, and gives every permitted caller the same answer for the same payload (AC-41, AC-42)', function () {
    $w = Decide::make();
    $id = strtoupper((string) Str::ulid());
    World::send(qa44yBody($w, $id), $w['employee']);
    $nobody = LeaveSeed::nobody('qy-nobody'.uniqid());
    $viewer = LeaveSeed::actor('qy-viewer'.uniqid(), [LeavePermissions::VIEW], $w['branch']);

    // Without the key the answer is the same for a stored id (identical or different payload) and for an unused one.
    foreach ([qa44yBody($w, $id), qa44yBody($w, $id, ['from_date' => '2026-12-09']), qa44yBody($w, strtoupper((string) Str::ulid()))] as $body) {
        foreach ([$nobody, $viewer, null] as $actor) {
            $refused = HrRefusals::capture(fn () => World::send($body, $actor));
            expect($refused->reason)->toBe(HrRefusal::NotPermitted);
        }
    }

    // Employee X's id replayed by manager Y for the same employee with the same payload answers as a replay; Y has the other key.
    expect(World::send(qa44yBody($w, $id), $w['manager'])->replayed)->toBeTrue();
    // The employee cannot replay an id for a different employee: not_permitted (the actor is not that employee and lacks the key).
    $stranger = LeaveSeed::employee('qy-stranger'.uniqid());
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(qa44yBody($w, $id, ['employee_id' => $stranger]), $w['employee']));
});

it('is not a replay when no id is sent: an identical second request overlaps, and a generated id is a fresh ULID each time (AC-41)', function () {
    $w = Decide::make();
    $one = World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']));
    $two = World::request($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);

    expect($one->id)->not->toBe($two->id)
        ->and(preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $one->id))->toBe(1)
        ->and($one->replayed)->toBeFalse();
});

it('refuses an id that is not a well-formed ULID, including look-alikes, before anything is stored (AC-30)', function () {
    $w = Decide::make();
    $before = World::counts();

    foreach (['', ' ', 'abc', str_repeat('0', 25), str_repeat('0', 27), '8'.str_repeat('0', 25), str_repeat('I', 26), str_repeat('L', 26), str_repeat('O', 26), str_repeat('U', 26), '01J'.str_repeat('0', 22).'!', 7, [], true] as $bad) {
        $refused = HrRefusals::capture(fn () => World::request($w, ['id' => $bad, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']));
        expect($refused->reason)->toBe(HrRefusal::Validation, json_encode($bad))->and(LeaveSeed::names($refused, 'id'))->toBeTrue(json_encode($bad));
    }

    expect(World::counts())->toBe($before);
});
