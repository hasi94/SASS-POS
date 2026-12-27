<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - the settings hierarchy as the clock event reads it (AC-12, AC-13)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * A setting at terminal level, written directly (the seed helper names the company and branch levels only).
 */
function qa41sTerminal(string $terminalId, string $key, mixed $value): string
{
    $id = strtoupper((string) Str::ulid());

    AttendanceSeed::connection()->table('settings')->insert([
        'id' => $id, 'scope_type' => 'terminal', 'scope_id' => $terminalId, 'key' => $key,
        'value' => json_encode($value), 'updated_by' => null, 'created_at' => AttendanceSeed::NOW, 'updated_at' => AttendanceSeed::NOW,
    ]);

    return $id;
}

it('reads a device limit from the terminal first, then the branch, then the company, then the registry default (AC-13)', function () {
    $w = World::make();
    $terminal = AttendanceSeed::terminal($w['branch']);
    $reader = static fn (?string $branch, ?string $terminal): int => app(AttendancePolicyReader::class)->at($branch, $terminal)->futureSkewSeconds;
    $key = AttendanceSettings::FUTURE_SKEW_SECONDS;

    expect($reader($w['branch'], $terminal))->toBe(300);

    $company = AttendanceSeed::setting('company', null, $key, 600);
    expect($reader($w['branch'], $terminal))->toBe(600)
        ->and($reader(null, null))->toBe(600);

    $branch = AttendanceSeed::setting('branch', $w['branch'], $key, 120);
    expect($reader($w['branch'], $terminal))->toBe(120)
        ->and($reader($w['other'], null))->toBe(600);

    qa41sTerminal($terminal, $key, 0);
    expect($reader($w['branch'], $terminal))->toBe(0)
        ->and($reader($w['branch'], null))->toBe(120);

    // With the branch value cleared the company value applies again (the terminal's own still wins for the terminal).
    AttendanceSeed::connection()->table('settings')->where('id', $branch)->delete();
    expect($reader($w['branch'], null))->toBe(600)
        ->and($reader($w['branch'], $terminal))->toBe(0);

    AttendanceSeed::connection()->table('settings')->where('id', $company)->delete();
    expect($reader($w['branch'], null))->toBe(300);
});

it('lets one terminal be stricter than its branch for the same event at the same instant (AC-33)', function () {
    $w = World::make();
    $strict = AttendanceSeed::terminal($w['branch']);
    qa41sTerminal($strict, AttendanceSettings::FUTURE_SKEW_SECONDS, 0);

    $event = fn (string $terminal) => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:30:01.000Z'], $w['worker'], $terminal);

    World::refused(HrRefusal::TimeInFuture, fn () => $event($strict));
    expect(World::punches())->toBe([]);

    // The other till at the same branch has the default 300 seconds: the same event is accepted there.
    expect($event($w['terminal'])->timeSource)->toBe('device');
});

it('moves the stale limit with a branch setting for the event and for the open-session report alike (AC-36, AC-53)', function () {
    $w = World::make('2026-03-02 03:30:00.000');
    AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-01T19:30:00Z', '2026-03-02');

    // 8 hours in: a limit of 8 hours is exactly not stale, a limit of 7 is stale.
    AttendanceSeed::setting('company', null, AttendanceSettings::MAX_SESSION_HOURS, 8);
    $list = static fn (): array => app(ListOpenSessionsHandler::class)->handle(
        new ListOpenSessions([], null, null, AttendanceSeed::admin('qa41-admin-'.uniqid())),
    )->items;

    expect($list()[0]['stale'])->toBeFalse();
    World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));

    AttendanceSeed::setting('branch', $w['branch'], AttendanceSettings::MAX_SESSION_HOURS, 7);

    expect($list()[0]['stale'])->toBeTrue();
    World::refused(HrRefusal::SessionStale, fn () => World::self($w, 'clock_out'));
});
