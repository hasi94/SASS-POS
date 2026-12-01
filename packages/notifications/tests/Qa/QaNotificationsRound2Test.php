<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptOutcome;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveries;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveriesHandler;
use Flexipos\Notifications\Rendering\Masking;
use Flexipos\Notifications\Rendering\PlainText;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 QA round 2 - the review-fix round, end to end
|--------------------------------------------------------------------------
|
| W-2 (a row this version cannot read is failed for good, once), W-7 (a
| pasted secret used as a credential key name is never echoed), S-3 (an
| address with a control character is a failed delivery, never queued), S-4
| (the wider secret-word list: what it refuses that is innocent, and where a
| key name is still echoed), S-2 (zero-width characters stripped, a ZWJ emoji
| sequence therefore changes in plain text, not in an e-mail body).
|
| Characterisation cases are labelled RISK: they pin what is true today so a
| later change is a conscious one; they are not endorsements.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    app()->forgetInstance(CredentialVault::class);
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    app()->forgetInstance('encrypter');
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<string, mixed>  $fields
 */
function qaR2Create(array $fields, ?string $actor): string
{
    return app(CreateChannelConfigHandler::class)->handle(new CreateChannelConfig($fields, $actor))->configId;
}

it('fails a row with an unreadable channel once, counts no attempt, and the sweep never re-emits it (W-2)', function () {
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    $customer = NotificationsSeed::customer('Jane', ['email' => 'jane@example.test']);
    $id = NotificationsSeed::delivery(['recipient_id' => $customer, 'channel' => 'telex-9f3c']);

    $sweep = fn (): int => app(DispatchDueDeliveriesHandler::class)->handle(new DispatchDueDeliveries)->requeued;

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 11:00:00.000'));

    expect($sweep())->toBe(1)
        ->and(app(AttemptDeliveryHandler::class)->handle(new AttemptDelivery($id)))->toBe(AttemptOutcome::Failed);

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();

    expect($row)->toMatchArray(['status' => 'failed', 'error_code' => 'delivery_corrupt', 'attempts' => 0])
        ->and((string) $row['error'])->not->toContain('telex')
        ->and($sweep())->toBe(0);
});

it('never echoes a caller-chosen credential key name, whatever it holds (W-7)', function () {
    $actor = NotificationsSeed::admin();
    $secretAsKey = 'sk_live_QA-FAKE-NOT-A-SECRET-41d9';

    $refused = NotificationsRefusals::capture(fn () => qaR2Create([
        'channel' => 'email', 'provider' => 'log', 'credentials' => [$secretAsKey => 'x'],
    ], $actor));

    $everything = $refused->getMessage().json_encode($refused->context).(string) $refused->field.$refused->getTraceAsString();

    expect($refused->reason)->toBe(NotificationRefusal::CredentialFieldUnknown)
        ->and(str_contains($everything, $secretAsKey) ? 'key name echoed' : null)->toBeNull()
        ->and($refused->context)->toBe(['count' => 1, 'declared' => ['sandbox_token']]);
});

it('records a control character or invalid UTF-8 in a customer address as failed recipient_address_invalid, replays it, and queues nothing (S-3)', function (string $address) {
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    NotificationsSeed::template('order.receipt', 'email', 'en');
    $customer = NotificationsSeed::customer('Jane', ['email' => $address]);

    /** @var NotificationSender $sender */
    $sender = app(NotificationSender::class);
    $request = new NotificationRequest('order.receipt', 'email', null, 'customer', $customer, 'transactional', ['name' => 'Jo'], 'qa-r2-addr', null, null, null, null);

    $first = $sender->request($request);
    $replay = $sender->request($request);

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $first->deliveryId)->first();

    expect($first->status)->toBe(DeliveryStatus::Failed)
        ->and($first->errorCode)->toBe('recipient_address_invalid')
        ->and($replay->replayed)->toBeTrue()
        ->and($replay->deliveryId)->toBe($first->deliveryId)
        ->and($replay->errorCode)->toBe('recipient_address_invalid')
        ->and($row['recipient'])->toBeNull()
        ->and($row['attempts'])->toBe(0)
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0);
})->with([
    'CR LF header break' => ["x@b.test\r\nBcc: z"],
    'bare LF' => ["x@b.test\nz"],
    'NUL' => ["x@b.test\0"],
    'DEL' => ["x@b.test\x7F"],
    'C1 control' => ["x@b.test\u{0085}"],
    'tab inside' => ["x@b.\ttest"],
    'invalid UTF-8' => ["x@b.test\xC3\x28"],
]);

it('RISK: an address that is only odd, not control-bearing, is still queued as given (S-3 stops at control characters)', function (string $address) {
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    NotificationsSeed::template('order.receipt', 'email', 'en');
    $customer = NotificationsSeed::customer('Jane', ['email' => $address]);

    $receipt = app(NotificationSender::class)->request(
        new NotificationRequest('order.receipt', 'email', null, 'customer', $customer, 'transactional', ['name' => 'Jo'], 'qa-r2-odd', null, null, null, null)
    );

    expect($receipt->status)->toBe(DeliveryStatus::Queued);
})->with([
    'a display name and a comma list' => ['Jo <a@b.test>, c@d.test'],
    'no at sign' => ['not-an-address'],
    'a space inside' => ['a b@c.test'],
]);

it('RISK (S-4): the wider secret-word list refuses these innocent settings keys, and still accepts ordinary ones', function () {
    $actor = NotificationsSeed::admin();

    $refused = [];
    $accepted = [];

    foreach ([
        'capital', 'author', 'bypass', 'rapid', 'inside', 'passenger', 'compass', 'passport', 'residence', 'consider', 'sidebar',
        'monkey', 'keyboard', 'apiary', 'therapist', 'authority', 'sid', 'api_version', 'Auth_mode', 'password_hint',
        'region', 'retries', 'dry_run', 'timeout', 'locale', 'sender_name', 'reply_to', 'language', 'brand', 'currency', 'mode', 'endpoint', 'host', 'port', 'sandbox', 'priority',
    ] as $key) {
        try {
            qaR2Create(['channel' => 'email', 'provider' => 'log', 'settings' => [$key => 'v']], $actor);
            $accepted[] = $key;
        } catch (NotificationRefused $e) {
            $refused[] = $key;
            expect($e->reason)->toBe(NotificationRefusal::SecretInSettings);
        }

        NotificationsSeed::connection()->table('channel_configs')->delete();
    }

    fwrite(STDERR, "\nR2 S-4 refused=".implode(',', $refused)."\nR2 S-4 accepted=".implode(',', $accepted)."\n");

    expect($refused)->toBe(['capital', 'author', 'bypass', 'rapid', 'inside', 'passenger', 'compass', 'passport', 'residence', 'consider', 'sidebar', 'monkey', 'keyboard', 'apiary', 'therapist', 'authority', 'sid', 'api_version', 'Auth_mode', 'password_hint'])
        ->and($accepted)->toBe(['region', 'retries', 'dry_run', 'timeout', 'locale', 'sender_name', 'reply_to', 'language', 'brand', 'currency', 'mode', 'endpoint', 'host', 'port', 'sandbox', 'priority']);
});

it('RISK (S-4): secret_in_settings echoes the offending KEY names, never a value, so a secret pasted as a key name can reach the response', function () {
    $actor = NotificationsSeed::admin();
    $value = 'QA-FAKE-VALUE-NOT-A-SECRET-6b21';
    $keyWithSecretInside = 'ghp_api_QA-FAKE-KEY-NOT-A-SECRET-77aa';

    $refused = NotificationsRefusals::capture(fn () => qaR2Create([
        'channel' => 'email', 'provider' => 'log', 'settings' => [$keyWithSecretInside => $value, 'region' => 'eu'],
    ], $actor));

    $everything = $refused->getMessage().json_encode($refused->context).(string) $refused->field;

    expect($refused->reason)->toBe(NotificationRefusal::SecretInSettings)
        ->and(str_contains($everything, $value) ? 'VALUE echoed' : null)->toBeNull()
        ->and($refused->context)->toBe(['keys' => [$keyWithSecretInside]]);
});

it('RISK (S-2): plain text now loses a zero-width joiner, so a ZWJ emoji sequence is split; an e-mail body is only escaped and keeps it', function () {
    $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

    expect(PlainText::clean($family))->toBe("\u{1F468}\u{1F469}\u{1F467}")
        ->and(PlainText::clean("a\u{200B}b\u{200C}c\u{200D}d\u{200E}e\u{200F}f\u{061C}g\u{FEFF}h"))->toBe('abcdefgh')
        // the neighbours of the removed ranges stay
        ->and(PlainText::clean("\u{200A}\u{2010}\u{061B}\u{061D}\u{FEFE}\u{FF00}"))->toBe("\u{200A}\u{2010}\u{061B}\u{061D}\u{FEFE}\u{FF00}");
});

it('masks an address that is not valid UTF-8 without leaving a CR, LF or NUL in it (S-3, the byte pass)', function () {
    $masked = (string) Masking::address("x@b.test\r\nBcc: z\0\xC3\x28");

    expect(preg_match('/[\x00-\x1F\x7F]/', $masked))->toBe(0)
        ->and($masked)->toStartWith('x***@b.test');
});
