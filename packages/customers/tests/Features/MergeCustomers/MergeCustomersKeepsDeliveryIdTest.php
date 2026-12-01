<?php

declare(strict_types=1);

namespace Flexipos\Customers\Tests\Features\MergeCustomers;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Customers\Features\MergeCustomers\MergeCustomers;
use Flexipos\Customers\Features\MergeCustomers\MergeCustomersHandler;
use Flexipos\Customers\Tests\Support\CustomersSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040b plan step 26 - a merge keeps customer_communications.delivery_id (B11)
|--------------------------------------------------------------------------
|
| A new file, so MergeCustomersTest.php and CustomersSeed.php stay untouched
| (B15 allows exactly two edited customers tests). The communication is seeded
| through CustomersSeed's existing override argument.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/customers-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    customersEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 16:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

it('B11: a merge moves the communication to the target and keeps its delivery_id, and the one without a delivery stays null', function () {
    $source = CustomersSeed::customer('Source');
    $target = CustomersSeed::customer('Target');

    $deliveryId = (int) CustomersSeed::connection()->table('deliveries')->insertGetId([
        'ref' => strtoupper((string) Str::ulid()), 'channel' => 'email', 'template_key' => 'order.receipt', 'locale' => 'en',
        'category' => 'transactional', 'recipient_type' => 'customer', 'recipient_id' => $source, 'recipient' => 'a@example.test',
        'status' => 'sent', 'attempts' => 1, 'idempotency_key' => 'merge-keeps', 'idempotency_key_hash' => hash('sha256', 'merge-keeps'),
        'payload_hash' => str_repeat('a', 64), 'created_at' => CustomersSeed::NOW, 'updated_at' => CustomersSeed::NOW,
    ]);

    $linked = CustomersSeed::communication($source, ['channel' => 'email', 'delivery_id' => $deliveryId]);
    $plain = CustomersSeed::communication($source);

    /** @var MergeCustomersHandler $handler */
    $handler = app(MergeCustomersHandler::class);
    $handler->handle(new MergeCustomers($source, $target, null));

    $linkedRow = (array) CustomersSeed::connection()->table('customer_communications')->where('id', $linked)->first();
    $plainRow = (array) CustomersSeed::connection()->table('customer_communications')->where('id', $plain)->first();

    expect($linkedRow['customer_id'])->toBe($target)
        ->and((int) $linkedRow['delivery_id'])->toBe($deliveryId)
        ->and($plainRow['customer_id'])->toBe($target)
        ->and($plainRow['delivery_id'])->toBeNull();
});
