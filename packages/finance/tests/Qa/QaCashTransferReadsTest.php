<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\TransferStatus;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetTransfer\GetTransfer;
use Flexipos\Finance\Features\GetTransfer\GetTransferHandler;
use Flexipos\Finance\Features\ListTransfers\ListTransfers;
use Flexipos\Finance\Features\ListTransfers\ListTransfersHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-042 - reading transfers: paging, filters and the single read (AC-67, AC-68)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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

it('pages transfers newest first with a stable cursor, each exactly once, and filters by date, status and either account (AC-68)', function () {
    $w = cashWorld();
    CashSeed::entry($w['periods'][1], '2026-01-02', [[$w['cash'], '1000.0000', '0.0000'], [$w['equity'], '0.0000', '1000.0000']]);

    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $third = CashSeed::financialAccount(FinanceSeed::account('1030', ['subtype' => 'cash']), ['code' => 'THIRD']);
    $mover = FinanceSeed::actor('qtr-move', FinancePermissions::CASH_TRANSFER);
    $reverser = FinanceSeed::actor('qtr-rev', FinancePermissions::CASH_REVERSE);
    $viewer = FinanceSeed::actor('qtr-view', FinancePermissions::CASH_VIEW);

    $post = static function (string $from, string $to, string $date) use ($mover): string {
        $id = strtoupper((string) Str::ulid());

        app(PostTransferHandler::class)->handle(new PostTransfer([
            'transfer_id' => $id, 'from_financial_account_id' => $from, 'to_financial_account_id' => $to, 'amount' => '1', 'transfer_date' => $date,
        ], $mover));

        return $id;
    };

    // Five transfers on two dates, three on the same day so the id has to break the tie; one is reversed.
    $ids = [
        $post($till, $bank, '2026-03-10'),
        $post($till, $bank, '2026-03-15'),
        $post($bank, $till, '2026-03-15'),
        $post($till, $third, '2026-03-15'),
        $post($third, $bank, '2026-03-20'),
    ];

    app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $ids[1], 'reversal_date' => '2026-03-21', 'reason' => 'x'], $reverser));

    $list = static fn (array $filters = [], mixed $size = null, mixed $afterDate = null, mixed $afterId = null) => app(ListTransfersHandler::class)->handle(new ListTransfers($filters, $size, $afterDate, $afterId, $viewer));

    // The whole set, two at a time: newest date first, then the greater id first, every transfer once.
    $seen = [];
    $afterDate = null;
    $afterId = null;
    $pages = 0;

    do {
        $page = $list([], 2, $afterDate, $afterId);
        $pages++;

        foreach ($page->rows as $row) {
            $seen[] = $row['transfer_id'];
        }

        Assert::assertLessThanOrEqual(2, count($page->rows));

        $afterDate = $page->nextAfterTransferDate;
        $afterId = $page->nextAfterTransferId;
    } while ($afterDate !== null && $pages < 10);

    $expected = $ids;
    usort($expected, static function (string $a, string $b) use ($ids): int {
        $dates = ['2026-03-10', '2026-03-15', '2026-03-15', '2026-03-15', '2026-03-20'];
        $da = $dates[array_search($a, $ids, true)];
        $db = $dates[array_search($b, $ids, true)];

        return $da === $db ? strcmp($b, $a) : strcmp($db, $da);
    });

    Assert::assertSame(3, $pages);
    Assert::assertSame($expected, $seen);
    Assert::assertCount(5, array_unique($seen));

    // A summary row carries no movement and no entry number.
    $row = $list([], 1)->rows[0];

    Assert::assertSame(['transfer_id', 'transfer_date', 'from_financial_account_id', 'to_financial_account_id', 'amount', 'reference', 'description', 'status', 'journal_entry_id'], array_keys($row));

    // The date bounds are inclusive, the status splits posted from reversed, the account matches either side.
    $dates = static fn (array $filters): array => array_values(array_unique(array_column($list($filters)->rows, 'transfer_date')));

    Assert::assertSame(['2026-03-15'], $dates(['from' => '2026-03-15', 'to' => '2026-03-15']));
    Assert::assertSame(['2026-03-20', '2026-03-15'], $dates(['from' => '2026-03-15', 'to' => '2026-03-20']));
    Assert::assertSame([$ids[1]], array_column($list(['status' => 'reversed'])->rows, 'transfer_id'));
    Assert::assertCount(4, $list(['status' => 'posted'])->rows);
    Assert::assertCount(1, $list(['financial_account_id' => $third, 'to' => '2026-03-15'])->rows);
    Assert::assertCount(2, $list(['financial_account_id' => strtolower($third)])->rows);
    Assert::assertCount(4, $list(['financial_account_id' => $bank])->rows);
    Assert::assertSame([], $list(['from' => '2026-04-01'])->rows);
    Assert::assertSame([], $list(['from' => '2026-03-20', 'to' => '2026-03-10'])->rows);

    // Every bad filter, size and cursor is refused, never ignored, and never clamped.
    foreach ([
        'from unpadded' => [['from' => '2026-3-1'], null, null, null, FinanceRefusal::Validation],
        'to impossible' => [['to' => '2026-02-30'], null, null, null, FinanceRefusal::Validation],
        'status capital' => [['status' => 'Posted'], null, null, null, FinanceRefusal::Validation],
        'status unknown' => [['status' => 'cancelled'], null, null, null, FinanceRefusal::Validation],
        'account not an id' => [['financial_account_id' => 'abc'], null, null, null, FinanceRefusal::Validation],
        'unknown filter' => [['currency' => 'USD'], null, null, null, FinanceRefusal::Validation],
        'size zero' => [[], 0, null, null, FinanceRefusal::PageSizeInvalid],
        'size over the maximum' => [[], 201, null, null, FinanceRefusal::PageSizeInvalid],
        'size a string' => [[], '5', null, null, FinanceRefusal::PageSizeInvalid],
        'cursor half' => [[], 2, '2026-03-15', null, FinanceRefusal::CursorInvalid],
        'cursor half the other way' => [[], 2, null, $ids[0], FinanceRefusal::CursorInvalid],
        'cursor bad date' => [[], 2, '2026-03-32', $ids[0], FinanceRefusal::CursorInvalid],
        'cursor bad id' => [[], 2, '2026-03-15', 'nope', FinanceRefusal::CursorInvalid],
    ] as $label => [$filters, $size, $afterDate, $afterId, $reason]) {
        $refused = cashRefusal(fn () => $list($filters, $size, $afterDate, $afterId));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
    }

    // The single read: any letter case, both movements signed, the reversal recorded, and an unknown or malformed id refused apart.
    $get = static fn (mixed $id) => app(GetTransferHandler::class)->handle(new GetTransfer($id, $viewer));
    $one = $get(strtolower($ids[1]));

    Assert::assertSame(TransferStatus::Reversed, $one->status);
    Assert::assertSame('-1.0000', $one->outAmount);
    Assert::assertSame('1.0000', $one->inAmount);
    Assert::assertSame('1.0000', $one->amount);
    Assert::assertSame('JE-000002', $one->journalEntryNumber);
    Assert::assertSame('JE-000006', $one->reversalEntryNumber);
    Assert::assertNotNull($one->reversalEntryNumber);
    Assert::assertFalse($one->replayed);
    Assert::assertSame(TransferStatus::Posted, $get($ids[0])->status);

    foreach ([[strtoupper((string) Str::ulid()), FinanceRefusal::TransferNotFound], ['nope', FinanceRefusal::InvalidTransferId], [null, FinanceRefusal::InvalidTransferId], [12, FinanceRefusal::InvalidTransferId]] as [$id, $reason]) {
        $refused = cashRefusal(fn () => $get($id));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, json_encode($id));
        Assert::assertSame($reason, $refused->reason, json_encode($id));
    }
});
