<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ReverseJournalEntry;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\PostedEntry;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-033 plan step D2 - ReverseJournalEntry (AC-70, AC-73)
|--------------------------------------------------------------------------
|
| The handler owns the transaction, so every call here is made outside one. A
| module reversing its own document calls the service directly and needs no key
| (AC-58, covered with the service); this is the human path.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/journal-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function reverseEntryAs(?string $actor, mixed $id, mixed $date = '2026-03-20', mixed $reason = 'mistake'): PostedEntry
{
    return app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($id, $date, $reason, $actor));
}

function reverseReverser(): string
{
    return FinanceSeed::actor('reverser', FinancePermissions::JOURNAL_REVERSE);
}

it('reverses an entry as the employee, in its own transaction, with one audit row (AC-70)', function () {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $original = jrnPost(jrnBody($world), $world['actor']);
    $connection = FinanceSeed::connection();
    $before = jrnState();

    expect($connection->transactionLevel())->toBe(0);

    $reversal = reverseEntryAs($reverser, $original->id);

    expect($connection->transactionLevel())->toBe(0)
        ->and($reversal->replayed)->toBeFalse()
        ->and($reversal->number)->toBe('JE-000002')
        ->and(jrnEntry($original->id)['status'])->toBe('reversed')
        ->and(jrnEntry($original->id)['reversed_by_id'])->toBe($reversal->id)
        ->and(jrnEntry($reversal->id))->toMatchArray([
            'source_type' => 'reversal', 'source_id' => $original->id, 'reversal_of_id' => $original->id,
            'posted_by' => $reverser, 'created_by' => $reverser, 'description' => 'mistake',
        ])
        ->and(jrnState())->toBe(['entries' => $before['entries'] + 1, 'lines' => $before['lines'] + 2, 'audit' => $before['audit'] + 1, 'next' => 3]);

    $audit = array_values(array_filter(FinanceSeed::audit(), static fn (array $row): bool => $row['action'] === 'journal_entry_reversed'));

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['actor_id'])->toBe($reverser)
        ->and($audit[0]['subject_id'])->toBe($reversal->id);
});

it('replays an identical reversal and refuses a different one, with nothing written (AC-70)', function () {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $original = jrnPost(jrnBody($world), $world['actor']);

    $first = reverseEntryAs($reverser, $original->id);
    $before = jrnState();

    expect(reverseEntryAs($reverser, $original->id)->replayed)->toBeTrue()
        ->and(reverseEntryAs($reverser, $original->id)->id)->toBe($first->id);

    $refusal = null;

    try {
        reverseEntryAs($reverser, $original->id, '2026-03-21');
    } catch (PostingRefused $refusal) {
        // expected
    }

    expect($refusal)->not->toBeNull()
        ->and($refusal->reason)->toBe(PostingRefusal::AlreadyReversed)
        ->and(jrnState())->toBe($before);
});

it('passes the service refusals through unchanged, rolled back, and leaves the connection out of a transaction (AC-70)', function (mixed $id, mixed $date, mixed $reason, PostingRefusal $expected) {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $original = jrnPost(jrnBody($world), $world['actor']);
    $before = jrnState();

    $refusal = null;

    try {
        reverseEntryAs($reverser, $id === 'ORIGINAL' ? $original->id : $id, $date, $reason);
    } catch (PostingRefused $refusal) {
        // expected
    }

    expect($refusal)->not->toBeNull()
        ->and($refusal->reason)->toBe($expected)
        ->and(jrnState())->toBe($before)
        ->and(jrnEntry($original->id)['status'])->toBe('posted')
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(function () {
    return [
        'an unknown entry' => [(string) Str::ulid(), '2026-03-20', 'x', PostingRefusal::EntryNotFound],
        'a malformed id' => ['not-an-id', '2026-03-20', 'x', PostingRefusal::EntryNotFound],
        'a missing date' => ['ORIGINAL', null, 'x', PostingRefusal::InvalidDate],
        'a blank reason' => ['ORIGINAL', '2026-03-20', '  ', PostingRefusal::ReasonRequired],
        'a date before the original' => ['ORIGINAL', '2026-03-14', 'x', PostingRefusal::ReversalBeforeOriginal],
    ];
});

// ------------------------------------------------------------------ T-042 step E4 (plan Q-1)

it('refuses to reverse an entry a transfer owns, before any transaction, and names the source (T-042 E4, reversal_owned_by_source)', function () {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $transferId = (string) Str::ulid();
    $owned = jrnPost(jrnBody($world, ['source_type' => 'bank_transaction', 'source_id' => $transferId, 'source_purpose' => 'transfer']), $world['actor']);
    $before = jrnState();

    [$statements, $thrown] = jrnStatements(fn () => reverseEntryAs($reverser, strtolower($owned->id)));

    expect($thrown)->toBeInstanceOf(FinanceRefused::class)
        ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::ReversalOwnedBySource)
        ->and($thrown instanceof FinanceRefused ? $thrown->field : null)->toBe('entry_id')
        ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['source_type' => 'bank_transaction', 'source_id' => strtoupper($transferId)])
        ->and(jrnState())->toBe($before)
        ->and(jrnEntry($owned->id)['status'])->toBe('posted')
        ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    // The permission is still the first statement: a caller without it learns nothing about whose entry this is.
    $outsider = FinanceSeed::actor('outsider', FinancePermissions::JOURNAL_VIEW);

    [$silent, $refused] = jrnStatements(fn () => reverseEntryAs($outsider, $owned->id));

    expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::NotPermitted)
        ->and(jrnStatementsOn($silent, 'journal_entries'))->toBe([]);
});

it('still reverses an opening entry and any entry another source owns (T-042 E4, AC-23)', function (string $type) {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $entry = jrnPost(jrnBody($world, ['source_type' => $type, 'source_id' => (string) Str::ulid()]), $world['actor']);

    $reversal = reverseEntryAs($reverser, $entry->id);

    expect($reversal->replayed)->toBeFalse()
        ->and(jrnEntry($entry->id)['status'])->toBe('reversed');
})->with(['opening', 'sale', 'manual']);

// ------------------------------------------------------------------ T-043 step D2 (AC-49, AC-50, D-13)

it('refuses to reverse an entry any bank document owns, for each of the eight purposes, with a neutral message, nothing written and no transaction (T-043 AC-49)', function (string $purpose) {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $sourceId = (string) Str::ulid();
    $owned = jrnPost(jrnBody($world, ['source_type' => 'bank_transaction', 'source_id' => $sourceId, 'source_purpose' => $purpose]), $world['actor']);
    $before = jrnState();
    $began = 0;

    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    [$statements, $thrown] = jrnStatements(fn () => reverseEntryAs($reverser, strtolower($owned->id)));

    expect($thrown)->toBeInstanceOf(FinanceRefused::class)
        ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::ReversalOwnedBySource)
        ->and($thrown instanceof FinanceRefused ? $thrown->field : null)->toBe('entry_id')
        ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['source_type' => 'bank_transaction', 'source_id' => strtoupper($sourceId)])
        ->and(jrnState())->toBe($before)
        ->and(jrnEntry($owned->id)['status'])->toBe('posted')
        ->and($began)->toBe(0)
        ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    // The message does not name a transfer when the entry is not a transfer's: it is not a contract, its code, field and context are.
    if ($purpose !== 'transfer') {
        expect(strtolower($thrown instanceof FinanceRefused ? $thrown->getMessage() : 'x'))->not->toContain('transfer');
    }

    // The permission is still the first statement: a caller without it learns nothing about whose entry this is.
    $outsider = FinanceSeed::actor('outsider-'.$purpose, FinancePermissions::JOURNAL_VIEW);

    [$silent, $refused] = jrnStatements(fn () => reverseEntryAs($outsider, $owned->id));

    expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::NotPermitted)
        ->and(jrnStatementsOn($silent, 'journal_entries'))->toBe([]);
})->with(['transfer', 'deposit', 'withdrawal', 'bank_charge', 'interest', 'adjustment', 'cash_in', 'cash_out']);

it('keeps the guard on the source type alone: an entry of another source type stays reversible whatever its purpose (T-043 AC-49)', function () {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $entry = jrnPost(jrnBody($world, ['source_type' => 'sale', 'source_id' => (string) Str::ulid(), 'source_purpose' => 'deposit']), $world['actor']);

    expect(reverseEntryAs($reverser, $entry->id)->replayed)->toBeFalse()
        ->and(jrnEntry($entry->id)['status'])->toBe('reversed');
});

// ------------------------------------------------------------------ T-046 step F3 (AC-70, plan Ruling 12)

it('refuses to reverse an entry an expense payment owns, before any transaction, with the neutral message, nothing written and the source named (T-046 AC-70)', function () {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $paymentId = (string) Str::ulid();
    $owned = jrnPost(jrnBody($world, ['source_type' => 'expense_payment', 'source_id' => $paymentId, 'source_purpose' => 'payment']), $world['actor']);
    $before = jrnState();
    $began = 0;

    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    [$statements, $thrown] = jrnStatements(fn () => reverseEntryAs($reverser, strtolower($owned->id)));

    expect($thrown)->toBeInstanceOf(FinanceRefused::class)
        ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::ReversalOwnedBySource)
        ->and($thrown instanceof FinanceRefused ? $thrown->field : null)->toBe('entry_id')
        ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['source_type' => 'expense_payment', 'source_id' => strtoupper($paymentId)])
        ->and(strtolower($thrown instanceof FinanceRefused ? $thrown->getMessage() : 'x'))->not->toContain('bank')
        ->and(jrnState())->toBe($before)
        ->and(jrnEntry($owned->id)['status'])->toBe('posted')
        ->and($began)->toBe(0)
        ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    // A caller holding only the journal view key learns nothing about whose entry this is: no journal_entries statement.
    $outsider = FinanceSeed::actor('outsider-expense', FinancePermissions::JOURNAL_VIEW);

    [$silent, $refused] = jrnStatements(fn () => reverseEntryAs($outsider, $owned->id));

    expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::NotPermitted)
        ->and(jrnStatementsOn($silent, 'journal_entries'))->toBe([]);
});

it('does not reverse the reversal entry of a reversed expense payment here: the service refuses it as not reversible, unchanged (T-046 AC-70)', function () {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $owned = jrnPost(jrnBody($world, ['source_type' => 'expense_payment', 'source_id' => (string) Str::ulid(), 'source_purpose' => 'payment']), $world['actor']);
    $reversal = jrnReverse($owned->id, '2026-03-20', 'Reversal of expense payment', $world['actor']);
    $before = jrnState();

    $refusal = null;

    try {
        reverseEntryAs($reverser, $reversal->id);
    } catch (PostingRefused $refusal) {
        // expected
    }

    expect($refusal)->not->toBeNull()
        ->and($refusal->reason)->toBe(PostingRefusal::NotReversible)
        ->and(jrnState())->toBe($before);
});

it('keeps the guard on bank_transaction and expense_payment only: a manual entry whose purpose is payment stays reversible (T-046 AC-70)', function () {
    $world = jrnWorld();
    $reverser = reverseReverser();
    $entry = jrnPost(jrnBody($world, ['source_type' => 'manual', 'source_id' => (string) Str::ulid(), 'source_purpose' => 'payment']), $world['actor']);

    expect(reverseEntryAs($reverser, $entry->id)->replayed)->toBeFalse()
        ->and(jrnEntry($entry->id)['status'])->toBe('reversed');
});
