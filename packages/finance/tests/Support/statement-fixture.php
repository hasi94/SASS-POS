<?php

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Contracts\Finance\PostedEntry;
use Flexipos\Finance\Tests\Support\FinanceSeed;

/*
|--------------------------------------------------------------------------
| File-scope helpers shared by the financial statements' tests (T-049 plan
| Ruling 7, steps C2 to E2)
|--------------------------------------------------------------------------
|
| `require_once`d next to `journal-fixture.php` and `cash-fixture.php`. Every
| function name starts `stm` so it cannot collide with another file's helpers
| (Pest declares them globally). Postings go through the posting service,
| which is the one writer of the journal; only the cases a service refuses to
| write (a draft, an unbalanced line) are written raw.
*/

require_once __DIR__.'/journal-fixture.php';
require_once __DIR__.'/cash-fixture.php';

/**
 * A branch whose id is upper case, so a line's `branch_id` dimension (always folded) satisfies its foreign key.
 */
function stmBranch(): string
{
    $id = AccessSeed::branch();
    $upper = strtoupper($id);

    if ($upper !== $id) {
        FinanceSeed::connection()->table('branches')->where('id', $id)->update(['id' => $upper]);
    }

    return $upper;
}

/**
 * One two-line `manual` entry through the posting service: `$debit` debited and `$credit` credited with `$amount`.
 * A line branch goes in the line's `branch_id` dimension; an entry branch in `$over['branch_id']`.
 *
 * @param  array<string, mixed>  $over  entry-level keys to add or replace
 */
function stmPost(string $date, string $debit, string $credit, string $amount, array $over = [], ?string $debitBranch = null, ?string $creditBranch = null, ?string $actor = null): PostedEntry
{
    $debitLine = ['account_id' => $debit, 'debit' => $amount];
    $creditLine = ['account_id' => $credit, 'credit' => $amount];

    if ($debitBranch !== null) {
        $debitLine['branch_id'] = $debitBranch;
    }

    if ($creditBranch !== null) {
        $creditLine['branch_id'] = $creditBranch;
    }

    return jrnPost(array_merge([
        'source_type' => 'manual',
        'source_id' => null,
        'entry_date' => $date,
        'description' => 'Statement fixture '.$date,
        'lines' => [$debitLine, $creditLine],
    ], $over), $actor);
}
