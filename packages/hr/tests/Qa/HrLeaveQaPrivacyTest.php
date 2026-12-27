<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeave;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeave;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveType;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveType;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveType;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlement;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveType;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeave;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeave;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeaveHandler;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveType;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as Decide;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| T-044 QA - free text never leaves the tables it was typed into (AC-63, AC-64, AC-43)
|--------------------------------------------------------------------------
|
| A distinctive sentinel is planted as the reason of a request, as each decision
| note, as the cancel note and as a ledger note. It is then looked for, in every
| form a writer can leave it in, in: every audit row, every log record, every
| refusal (message, field and context), and every error raised by a database
| failure forced on the write of a row that carries it. The failure is a real
| SQLite trigger that aborts the statement, so the framework builds the
| QueryException itself, as it would from an engine.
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

/** @return array<string, string> label => sentinel (at least 12 characters, with a space and a quote in the middle) */
function qa44vSentinels(): array
{
    $tag = strtoupper(bin2hex(random_bytes(5)));

    return [
        'reason' => "QA44REASON{$tag} it's private",
        'decision' => "QA44DECIDE{$tag} it's private",
        'cancel' => "QA44CANCEL{$tag} it's private",
        'ledger' => "QA44LEDGER{$tag} it's private",
    ];
}

/**
 * Every form a writer can leave a value in.
 *
 * @return list<string>
 */
function qa44vForms(string $value): array
{
    return array_values(array_unique([$value, addslashes($value), substr((string) json_encode($value), 1, -1), rawurlencode($value), urlencode($value), strrev($value), str_replace("'", "''", $value)]));
}

/**
 * @param  array<string, string>  $sentinels
 * @return list<string> the labels found in this text
 */
function qa44vFind(string $text, array $sentinels): array
{
    $found = [];

    foreach ($sentinels as $label => $value) {
        foreach (qa44vForms($value) as $form) {
            if ($form !== '' && str_contains($text, $form)) {
                $found[] = $label;

                break;
            }
        }
    }

    return $found;
}

/** Everything an exception shows to a caller or a log: message, field, context and the whole chain. */
function qa44vSurface(Throwable $e): string
{
    $parts = [];

    for ($cursor = $e; $cursor !== null; $cursor = $cursor->getPrevious()) {
        $parts[] = get_class($cursor).'|'.$cursor->getMessage().'|'.$cursor->getCode();

        if ($cursor instanceof HrRefused) {
            $parts[] = (string) $cursor->field.'|'.json_encode($cursor->context);
        }

        if ($cursor instanceof QueryException) {
            $parts[] = $cursor->getSql().'|'.json_encode($cursor->getBindings());
        }

        if ($cursor instanceof \PDOException) {
            $parts[] = json_encode($cursor->errorInfo);
        }
    }

    return implode("\n", $parts);
}

function qa44vAuditText(): string
{
    return json_encode(LeaveSeed::connection()->table('audit_logs')->get()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
}

/**
 * Every record the application logs from now on, as one text per record (message and context), in any channel: the
 * framework's own event for a logged message, so the capture does not depend on which channel or handler is configured.
 */
final class QaT044LogSink
{
    /** @var list<string> */
    private array $lines = [];

    public function hear(MessageLogged $logged): void
    {
        $this->lines[] = $logged->level.' '.$logged->message.' '.json_encode($logged->context);
    }

    public function text(): string
    {
        return implode("\n", $this->lines);
    }
}

function qa44vLogCapture(): QaT044LogSink
{
    $sink = new QaT044LogSink;

    app('events')->listen(MessageLogged::class, $sink->hear(...));

    return $sink;
}

it('keeps a sentinel reason and every note out of audit rows, logs and refusals across the whole life of a request (AC-64)', function () {
    $s = qa44vSentinels();
    $records = qa44vLogCapture();
    $w = Decide::make();
    $seen = [];

    try {
        // Request with the sentinel reason; the same payload under another reason is a replay conflict.
        $r = World::request($w, ['id' => '01J'.str_repeat('0', 22).'1', 'from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'reason' => $s['reason']]);
        $seen[] = qa44vSurface(HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::request($w, ['id' => $r->id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'reason' => $s['reason'].'x'])));
        // Refusals carrying the reason in the body: overlap, validation (dates), insufficient balance.
        $seen[] = qa44vSurface(HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'reason' => $s['reason']])));
        $seen[] = qa44vSurface(HrRefusals::expect(HrRefusal::DateOrder, fn () => World::request($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-07', 'reason' => $s['reason']])));
        $seen[] = qa44vSurface(HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => '2026-02-30', 'to_date' => '2026-12-07', 'reason' => $s['reason']])));
        $seen[] = qa44vSurface(HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14', 'reason' => $s['reason'], 'colour' => 'red'])));
        $seen[] = qa44vSurface(HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w, ['from_date' => '2027-01-04', 'to_date' => '2027-01-29', 'reason' => $s['reason']])));
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => World::request($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14', 'reason' => $s['reason'].str_repeat('x', 500)])));

        // Decisions with the sentinel notes, including refusals that carry a note.
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => app(RejectLeaveHandler::class)->handle(new RejectLeave($r->id, $w['branch'], $s['decision'], $w['employee']))));
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => app(RevokeLeaveHandler::class)->handle(new RevokeLeave($r->id, $w['branch'], $s['decision'], $w['approver']))));
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => app(CancelLeaveHandler::class)->handle(new CancelLeave($r->id, $w['branch'], $s['cancel'], $w['other']))));
        app(ApproveLeaveHandler::class)->handle(new ApproveLeave($r->id, $w['branch'], $w['approver']));
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => app(RejectLeaveHandler::class)->handle(new RejectLeave($r->id, $w['branch'], $s['decision'], $w['approver']))));
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => app(CancelLeaveHandler::class)->handle(new CancelLeave($r->id, $w['branch'], $s['cancel'].str_repeat('y', 500), $w['employee']))));
        app(RevokeLeaveHandler::class)->handle(new RevokeLeave($r->id, $w['branch'], $s['decision'], $w['approver']));

        $b = World::request($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09', 'reason' => $s['reason']])->id;
        app(RejectLeaveHandler::class)->handle(new RejectLeave($b, $w['branch'], $s['decision'], $w['approver']));
        $c = World::request($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10', 'reason' => $s['reason']])->id;
        app(CancelLeaveHandler::class)->handle(new CancelLeave($c, $w['branch'], $s['cancel'], $w['employee']));

        $admin = LeaveSeed::actor('qv-admin'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
        app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '1', 'note' => $s['ledger']], $admin));
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '-400', 'note' => $s['ledger']], $admin))));
        $seen[] = qa44vSurface(HrRefusals::capture(fn () => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '-20', 'note' => $s['ledger']], $admin))));
    } finally {
        // Nothing to release: the capture listener lives and dies with the application of this test.
    }

    // The planted text IS stored where it belongs (so the scans below are looking for something real) ...
    $stored = json_encode([LeaveSeed::connection()->table('leave_requests')->get()->all(), LeaveSeed::connection()->table('leave_ledger_entries')->get()->all()]);
    expect(qa44vFind((string) $stored, $s))->toContain('reason', 'decision', 'cancel', 'ledger');

    // ... and in no audit row, no log record and no refusal.
    expect(qa44vFind(qa44vAuditText(), $s))->toBe([], 'audit rows')
        ->and(LeaveSeed::connection()->table('audit_logs')->count())->toBeGreaterThan(6);

    $logged = $records->text();
    // The control: the capture does see a record when one is written (otherwise an empty capture would pass for a clean one).
    Log::warning('QA44 capture control '.$s['reason']);
    $afterControl = $records->text();
    expect(qa44vFind($afterControl, $s))->toBe(['reason'], 'the capture hears a logged record')
        ->and(qa44vFind($logged, $s))->toBe([], 'log records');

    $leaks = [];

    foreach ($seen as $i => $text) {
        $found = qa44vFind($text, $s);

        if ($found !== []) {
            $leaks[] = "refusal #{$i} shows ".implode(',', $found);
        }
    }

    expect($leaks)->toBe([], 'refusal surfaces: '.implode('; ', $leaks));
    expect(count($seen))->toBeGreaterThan(10);
});

/**
 * Run `$write` with a trigger that aborts the one statement kind, return what was thrown, and prove the same call works without it.
 *
 * @param  callable(): mixed  $write
 */
function qa44vFailing(string $when, string $table, callable $write): Throwable
{
    $db = LeaveSeed::connection();
    $db->unprepared("create trigger qa44_fail {$when} on {$table} begin select raise(abort, 'qa44 forced failure'); end");

    try {
        try {
            $write();
        } catch (Throwable $e) {
            return $e;
        }
    } finally {
        $db->unprepared('drop trigger if exists qa44_fail');
    }

    throw new \RuntimeException('the forced failure did not surface');
}

it('raises no free text from a database failure on a request insert, a request update and a ledger insert, and leaves nothing behind (AC-64)', function () {
    $s = qa44vSentinels();
    $w = Decide::make();
    $admin = LeaveSeed::actor('qv-admin2'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
    $before = World::counts();

    $insert = qa44vFailing('before insert', 'leave_requests', fn () => World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'reason' => $s['reason']]));
    $ledger = qa44vFailing('before insert', 'leave_ledger_entries', fn () => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '1', 'note' => $s['ledger']], $admin)));
    expect(World::counts())->toBe($before);

    $id = World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'reason' => $s['reason']])->id;
    $afterGood = World::counts();
    $reject = qa44vFailing('before update', 'leave_requests', fn () => app(RejectLeaveHandler::class)->handle(new RejectLeave($id, $w['branch'], $s['decision'], $w['approver'])));
    $cancel = qa44vFailing('before update', 'leave_requests', fn () => app(CancelLeaveHandler::class)->handle(new CancelLeave($id, $w['branch'], $s['cancel'], $w['employee'])));
    expect(World::counts())->toBe($afterGood)
        ->and(Decide::row($id)['status'])->toBe('pending');

    foreach (['request insert' => $insert, 'ledger insert' => $ledger, 'reject update' => $reject, 'cancel update' => $cancel] as $label => $error) {
        expect($error)->not->toBeInstanceOf(HrRefused::class, "{$label} is a failure, not a refusal")
            ->and(qa44vFind(qa44vSurface($error), $s))->toBe([], "{$label}: ".$error->getMessage())
            ->and($error->getMessage())->not->toContain('insert into')
            ->and($error->getMessage())->not->toContain('update "leave_requests"');
    }

    // The error names the table and operation: it is a real diagnosis, not a blank.
    expect($insert->getMessage())->toContain('leave_requests')
        ->and($ledger->getMessage())->toContain('leave_ledger_entries');

    // The control: with the trigger gone the same calls persist.
    app(RejectLeaveHandler::class)->handle(new RejectLeave($id, $w['branch'], $s['decision'], $w['approver']));
    expect(Decide::row($id)['status'])->toBe('rejected');
});

it('undoes the whole operation when the audit write fails after the change, for every write operation (AC-43, AC-64)', function () {
    $w = Decide::make();
    $admin = LeaveSeed::actor('qv-admin3'.uniqid(), [LeavePermissions::MANAGE_BALANCES, LeavePermissions::MANAGE_TYPES]);
    $tables = ['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances', 'audit_logs'];
    $snapshot = function () use ($tables): array {
        $out = [];

        foreach ($tables as $t) {
            $out[$t] = LeaveSeed::connection()->table($t)->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    };

    $approvable = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $rejectable = Decide::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $cancellable = Decide::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);
    $revokable = Decide::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']);
    Decide::approve($revokable, $w);
    $granted = LeaveSeed::type('QV-G');
    $spare = LeaveSeed::type('QV-S');
    $inactive = LeaveSeed::type('QV-I', ['is_active' => false]);

    $ops = [
        'request' => fn () => World::request($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']),
        'approve' => fn () => Decide::approve($approvable, $w),
        'reject' => fn () => Decide::reject($rejectable, $w),
        'cancel' => fn () => Decide::cancel($cancellable, $w),
        'revoke' => fn () => Decide::revoke($revokable, $w),
        'grant' => fn () => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $w['employee'], 'leave_type_id' => $granted, 'period_year' => 2026, 'days' => '5'], $admin)),
        'adjust' => fn () => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '1', 'note' => 'Forced rollback'], $admin)),
        'create type' => fn () => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType(['code' => 'QV-NEW', 'name' => 'New', 'is_paid' => true, 'requires_balance' => false, 'counts_as' => 'calendar_day', 'allows_half_day' => false, 'allows_negative_balance' => false], $admin)),
        'update type' => fn () => app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($spare, ['name' => 'Renamed'], $admin)),
        'deactivate type' => fn () => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($spare, $admin)),
        'reactivate type' => fn () => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType($inactive, $admin)),
        'delete type' => fn () => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($spare, $admin)),
    ];

    foreach ($ops as $label => $op) {
        $before = $snapshot();
        $error = null;

        try {
            HrFailingAudit::during($op);
        } catch (Throwable $e) {
            $error = $e;
        }

        expect($error)->not->toBeNull("{$label} did not reach the forced failure")
            ->and($error)->not->toBeInstanceOf(HrRefused::class, "{$label} was refused: ".($error?->getMessage() ?? ''))
            ->and($snapshot())->toBe($before, "{$label} left something behind");
    }

    // The control: each of the same calls succeeds without the failing writer.
    foreach ($ops as $label => $op) {
        $op();
    }

    expect(LeaveSeed::connection()->table('audit_logs')->count())->toBeGreaterThanOrEqual(count($ops));
});

it('writes no audit row for a refused, replayed or unchanged operation and none for a ledger entry as such (AC-63)', function () {
    $w = Decide::make();
    $admin = LeaveSeed::actor('qv-admin4'.uniqid(), [LeavePermissions::MANAGE_BALANCES, LeavePermissions::MANAGE_TYPES, LeavePermissions::VIEW]);
    $audits = fn () => LeaveSeed::connection()->table('audit_logs')->count();

    $created = app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType(['code' => 'QV-AUD', 'name' => 'Audit type', 'is_paid' => true, 'requires_balance' => false, 'counts_as' => 'calendar_day', 'allows_half_day' => false, 'allows_negative_balance' => false], $admin))->leaveTypeId;
    $id = '01J'.str_repeat('0', 22).'7';
    World::request($w, ['id' => $id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $one = $audits();
    $row = (array) LeaveSeed::connection()->table('audit_logs')->orderByDesc('id')->first();
    expect($row['action'])->toBe('leave_requested')->and($row['module'])->toBe('hr')->and($row['subject_type'])->toBe('leave_request')->and($row['subject_id'])->toBe($id)->and($row['actor_id'])->toBe($w['employee']);

    // Replay, refusal and a no-change update: nothing.
    World::request($w, ['id' => $id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    HrRefusals::capture(fn () => World::request($w, ['id' => $id, 'from_date' => '2026-12-08', 'to_date' => '2026-12-08']));
    HrRefusals::capture(fn () => Decide::approve($id, $w, $w['employee'], $w['branch']));
    app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($created, ['name' => 'Audit type'], $admin));
    expect($audits())->toBe($one, 'audit actions now: '.implode(',', LeaveSeed::connection()->table('audit_logs')->orderBy('id')->pluck('action')->all()));

    // A grant and an adjustment audit as the entry, with the entry as subject, and the note is not in them.
    $grant = app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $w['employee'], 'leave_type_id' => $w['calendar'], 'period_year' => 2027, 'days' => '3'], $admin));
    $adjust = app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $w['employee'], 'leave_type_id' => $w['calendar'], 'period_year' => 2027, 'days' => '-1', 'note' => 'QA44 adjust note text'], $admin));
    $rows = LeaveSeed::connection()->table('audit_logs')->whereIn('subject_id', [$grant->entryId, $adjust->entryId])->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('action')->sort()->values()->all())->toBe(['leave_balance_adjusted', 'leave_entitlement_granted'])
        ->and($rows->pluck('subject_type')->unique()->values()->all())->toBe(['leave_ledger_entry'])
        ->and(str_contains((string) json_encode($rows), 'QA44 adjust note text'))->toBeFalse()
        ->and($audits())->toBe($one + 2);

    // Approving writes one row, and the ledger entries of the approval none of their own.
    Decide::approve($id, $w);
    expect($audits())->toBe($one + 3);
});
