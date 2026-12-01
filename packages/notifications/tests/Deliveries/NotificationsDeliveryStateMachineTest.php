<?php

namespace Flexipos\Notifications\Tests\Deliveries;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Deliveries\DeliveryStateMachine;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| The delivery state machine (T-040 plan step 8, Ruling 9; AC-70)
|--------------------------------------------------------------------------
|
| Pure. All 36 (from, to) pairs are enumerated: exactly the moves AC-70 lists
| pass, and every other pair, a status to itself included, is refused.
*/

/**
 * The moves AC-70 names, as "from>to".
 *
 * @return list<string>
 */
function notificationsAllowedMoves(): array
{
    return [
        'queued>sent',
        'queued>failed',
        'queued>suppressed',
        'queued>delivered',
        'sent>delivered',
        'sent>bounced',
        'failed>queued',
    ];
}

it('allows exactly the moves AC-70 lists, out of all 36 pairs', function (DeliveryStatus $from, DeliveryStatus $to) {
    $expected = in_array($from->value.'>'.$to->value, notificationsAllowedMoves(), true);

    expect(DeliveryStateMachine::allowed($from, $to))->toBe($expected);
})->with(function () {
    foreach (DeliveryStatus::cases() as $from) {
        foreach (DeliveryStatus::cases() as $to) {
            yield $from->value.' to '.$to->value => [$from, $to];
        }
    }
});

it('enumerates 36 pairs and 7 allowed moves', function () {
    $pairs = 0;
    $allowed = 0;

    foreach (DeliveryStatus::cases() as $from) {
        foreach (DeliveryStatus::cases() as $to) {
            $pairs++;
            $allowed += DeliveryStateMachine::allowed($from, $to) ? 1 : 0;
        }
    }

    expect($pairs)->toBe(36)->and($allowed)->toBe(count(notificationsAllowedMoves()));
});

it('never moves a sent delivery back to queued, and never leaves a terminal state', function () {
    expect(DeliveryStateMachine::allowed(DeliveryStatus::Sent, DeliveryStatus::Queued))->toBeFalse();

    foreach ([DeliveryStatus::Suppressed, DeliveryStatus::Delivered, DeliveryStatus::Bounced] as $terminal) {
        expect(DeliveryStateMachine::isTerminal($terminal))->toBeTrue();

        foreach (DeliveryStatus::cases() as $to) {
            expect(DeliveryStateMachine::allowed($terminal, $to))->toBeFalse();
        }
    }

    expect(DeliveryStateMachine::isTerminal(DeliveryStatus::Queued))->toBeFalse()
        ->and(DeliveryStateMachine::isTerminal(DeliveryStatus::Sent))->toBeFalse()
        ->and(DeliveryStateMachine::isTerminal(DeliveryStatus::Failed))->toBeFalse();
});

it('lets queued reach delivered only for an in-app delivery', function () {
    DeliveryStateMachine::assertMove(DeliveryStatus::Queued, DeliveryStatus::Delivered, Channel::InApp);

    foreach ([Channel::Email, Channel::Sms, Channel::Whatsapp, Channel::Push] as $channel) {
        $refused = notificationsMoveRefusalOf(DeliveryStatus::Queued, DeliveryStatus::Delivered, $channel);

        expect($refused->reason)->toBe(NotificationRefusal::InvalidTransition);
    }
});

it('lets failed return to queued only by a manual retry', function () {
    DeliveryStateMachine::assertMove(DeliveryStatus::Failed, DeliveryStatus::Queued, Channel::Email, true);

    $refused = notificationsMoveRefusalOf(DeliveryStatus::Failed, DeliveryStatus::Queued, Channel::Email, false);

    expect($refused->reason)->toBe(NotificationRefusal::InvalidTransition);
});

it('does not let a manual-retry flag open any other move', function () {
    $refused = notificationsMoveRefusalOf(DeliveryStatus::Sent, DeliveryStatus::Queued, Channel::Email, true);

    expect($refused->reason)->toBe(NotificationRefusal::InvalidTransition);
});

it('names both ends of a refused move, and never in the message of another delivery', function () {
    $refused = notificationsMoveRefusalOf(DeliveryStatus::Delivered, DeliveryStatus::Queued, Channel::InApp);

    expect($refused->context)->toBe(['from' => 'delivered', 'to' => 'queued'])
        ->and($refused->getMessage())->toContain('delivered')->toContain('queued');
});

it('passes an ordinary allowed move without a word', function (string $from, string $to) {
    DeliveryStateMachine::assertMove(DeliveryStatus::from($from), DeliveryStatus::from($to), Channel::Email);

    expect(true)->toBeTrue();
})->with([
    'queued to sent' => ['queued', 'sent'],
    'queued to failed' => ['queued', 'failed'],
    'queued to suppressed' => ['queued', 'suppressed'],
    'sent to delivered' => ['sent', 'delivered'],
    'sent to bounced' => ['sent', 'bounced'],
]);

function notificationsMoveRefusalOf(DeliveryStatus $from, DeliveryStatus $to, Channel $channel, bool $manualRetry = false): NotificationRefused
{
    try {
        DeliveryStateMachine::assertMove($from, $to, $channel, $manualRetry);
    } catch (NotificationRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The move was accepted but should have been refused.');
}
