<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Support\Limits;
use Flexipos\Notifications\Support\TenantConnection;
use InvalidArgumentException;
use stdClass;

/**
 * The one writer of `deliveries.status` (T-040 plan Ruling 9, AC-70, AC-82).
 *
 * **Every status change in the package goes through a method here**, and
 * every move consults {@see DeliveryStateMachine} first: an illegal pair
 * throws `invalid_transition` and writes nothing. A source scan finds no
 * second `insert` or `update` on `deliveries` that names `status`; the
 * retention purge of T-040b deletes rows and is scanned for separately.
 *
 * **The caller passes the locked row.** Each method that moves a delivery
 * takes the row object the caller read with `FOR UPDATE` in its own
 * transaction, so the `from` status is the locked one, and a writer called
 * outside a transaction is the caller's bug, not something this class can
 * repair. One `$now` is passed in, so the timestamps a method writes are equal
 * to the millisecond where the dispatcher's due rule depends on it.
 *
 * **The three writes of `dispatched_at`** (AC-54, AC-79, AC-116):
 * {@see self::createQueued()} and {@see self::retryFromFailed()} set it, and
 * `next_attempt_at`, from the one value; {@see self::markDispatched()} sets it
 * alone. {@see self::defer()} and {@see self::scheduleRetry()} move
 * `next_attempt_at` forward and leave it, which is exactly what makes the row
 * due for the dispatcher later.
 */
class DeliveryWriter
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Creation: a row is born in one state, never "moved" there --------

    /**
     * A new `queued` delivery, due now and already dispatched (the request
     * writes its event in the same transaction). Returns its id. A second
     * insert of the same key digest throws the driver's unique violation,
     * which the caller turns into a replay.
     */
    public function createQueued(NewDelivery $new, CarbonImmutable $now): int
    {
        $at = self::at($now);

        return $this->insert($new, DeliveryStatus::Queued, null, $at, $at, $at);
    }

    /**
     * A new `suppressed` delivery: a consent refusal at request time. Not due,
     * never dispatched, no attempt counted (AC-66).
     */
    public function createSuppressed(NewDelivery $new, NotificationRefusal $reason, CarbonImmutable $now): int
    {
        return $this->insert($new, DeliveryStatus::Suppressed, $reason, null, null, self::at($now));
    }

    /**
     * A new `failed` delivery: a missing address at request time (AC-67).
     */
    public function createFailed(NewDelivery $new, NotificationRefusal $reason, CarbonImmutable $now): int
    {
        return $this->insert($new, DeliveryStatus::Failed, $reason, null, null, self::at($now));
    }

    // -- Moves ------------------------------------------------------------

    /**
     * `queued` to `sent`: the driver accepted (AC-74).
     */
    public function markSent(object $row, string $provider, ?string $providerRef, CarbonImmutable $now): void
    {
        $at = self::at($now);

        $this->move($row, DeliveryStatus::Sent, [
            'provider' => $provider,
            'provider_ref' => $providerRef === null ? null : mb_substr($providerRef, 0, Limits::PROVIDER_REF),
            'attempts' => (int) $row->attempts + 1,
            'last_attempt_at' => $at,
            'sent_at' => $at,
            'error_code' => null,
            'error' => null,
            'updated_at' => $at,
        ]);
    }

    /**
     * `queued` to `delivered` for an in-app delivery: written to the inbox in
     * the same transaction (AC-83).
     */
    public function markDelivered(object $row, CarbonImmutable $now): void
    {
        $at = self::at($now);

        $this->move($row, DeliveryStatus::Delivered, [
            'attempts' => (int) $row->attempts + 1,
            'last_attempt_at' => $at,
            'sent_at' => $at,
            'delivered_at' => $at,
            'error_code' => null,
            'error' => null,
            'updated_at' => $at,
        ]);
    }

    /**
     * `queued` to `failed`. `$countAttempt` is true when a driver was called
     * (a permanent failure, or the last transient one) and false for a
     * pre-call failure, which counts no attempt (AC-73).
     */
    public function markFailed(object $row, string $errorCode, ?string $error, bool $countAttempt, ?string $provider, CarbonImmutable $now): void
    {
        $at = self::at($now);

        $values = [
            'error_code' => mb_substr($errorCode, 0, Limits::ERROR_CODE),
            'error' => $error === null ? null : mb_substr($error, 0, Limits::ERROR),
            'updated_at' => $at,
        ];

        if ($provider !== null) {
            $values['provider'] = $provider;
        }

        if ($countAttempt) {
            $values['attempts'] = (int) $row->attempts + 1;
            $values['last_attempt_at'] = $at;
        }

        $this->move($row, DeliveryStatus::Failed, $values);
    }

    /**
     * `queued` to `failed` for a row that can never be attempted: a stored
     * `channel`, `recipient_type` or `category` this version does not know, or a
     * driver registry that cannot answer for the pair. Without this the attempt
     * would throw on every redispatch, forever. No attempt is counted. `$part` is a
     * fixed word naming what is unreadable, never a stored value, so the stored
     * `error` carries no address and no credential.
     *
     * The state machine is consulted with a fixed channel: the channel only
     * matters to the move to `delivered`, and this row's own may be the corrupt
     * value.
     */
    public function markCorrupt(object $row, string $part, CarbonImmutable $now): void
    {
        $this->move($row, DeliveryStatus::Failed, [
            'error_code' => NotificationRefusal::DeliveryCorrupt->value,
            'error' => "The stored {$part} cannot be read.",
            'updated_at' => self::at($now),
        ], channel: Channel::Email);
    }

    /**
     * `queued` to `failed` with `error_code = expired`: the retention purge's
     * first phase (T-040b B4, C-2). No attempt is counted and the stored
     * `error` is cleared, so the row says only that it expired.
     *
     * The state machine is consulted with a fixed channel, as in
     * {@see self::markCorrupt()}: the channel only matters to the move to
     * `delivered`, and a stale row's own may be a value this version cannot
     * read, which would otherwise throw and fail the tenant's whole purge.
     */
    public function markExpired(object $row, CarbonImmutable $now): void
    {
        $this->move($row, DeliveryStatus::Failed, [
            'error_code' => NotificationRefusal::Expired->value,
            'error' => null,
            'updated_at' => self::at($now),
        ], channel: Channel::Email);
    }

    /**
     * `queued` to `suppressed`: consent refused at the attempt. Attempts
     * unchanged, driver never called (AC-66).
     */
    public function markSuppressed(object $row, NotificationRefusal $reason, CarbonImmutable $now): void
    {
        $this->move($row, DeliveryStatus::Suppressed, [
            'error_code' => $reason->value,
            'error' => null,
            'updated_at' => self::at($now),
        ]);
    }

    /**
     * `failed` to `queued` by the manual retry, the one door back (AC-79).
     * `attempts` restarts at 0 and the errors are cleared (the caller keeps
     * them in its audit row). `next_attempt_at` and `dispatched_at` are the
     * same value, because the retry writes its own event in the same
     * transaction.
     */
    public function retryFromFailed(object $row, CarbonImmutable $now): void
    {
        $at = self::at($now);

        $this->move($row, DeliveryStatus::Queued, [
            'attempts' => 0,
            'next_attempt_at' => $at,
            'dispatched_at' => $at,
            'error_code' => null,
            'error' => null,
            'updated_at' => $at,
        ], manualRetry: true);
    }

    /**
     * `sent` to `delivered` or `bounced`: the internal operation a future
     * provider-callback task will call (AC-71). Nothing in production calls
     * it; the tests do.
     *
     * @throws InvalidArgumentException for any outcome but delivered or bounced
     */
    public function recordProviderOutcome(object $row, DeliveryStatus $outcome, CarbonImmutable $now): void
    {
        if ($outcome !== DeliveryStatus::Delivered && $outcome !== DeliveryStatus::Bounced) {
            throw new InvalidArgumentException('A provider outcome is delivered or bounced.');
        }

        $at = self::at($now);
        $values = ['updated_at' => $at];

        if ($outcome === DeliveryStatus::Delivered) {
            $values['delivered_at'] = $at;
        }

        $this->move($row, $outcome, $values);
    }

    // -- Not moves: the delivery stays queued -----------------------------

    /**
     * The daily limit was reached: stay `queued`, count no attempt, and wait
     * for the next UTC midnight (AC-77). `dispatched_at` is left alone, so the
     * dispatcher finds the row due again.
     */
    public function defer(object $row, DateTimeInterface $nextAttemptAt, CarbonImmutable $now): void
    {
        $this->assertQueued($row);

        $this->update((int) $row->id, [
            'next_attempt_at' => self::at($nextAttemptAt),
            'updated_at' => self::at($now),
        ]);
    }

    /**
     * A transient failure that has attempts left: stay `queued`, count the
     * attempt, keep the driver's code and (redacted) message, and wait for the
     * back-off (AC-75). `dispatched_at` is left alone.
     */
    public function scheduleRetry(object $row, string $errorCode, ?string $error, string $provider, DateTimeInterface $nextAttemptAt, CarbonImmutable $now): void
    {
        $this->assertQueued($row);

        $at = self::at($now);

        $this->update((int) $row->id, [
            'provider' => $provider,
            'attempts' => (int) $row->attempts + 1,
            'last_attempt_at' => $at,
            'error_code' => mb_substr($errorCode, 0, Limits::ERROR_CODE),
            'error' => $error === null ? null : mb_substr($error, 0, Limits::ERROR),
            'next_attempt_at' => self::at($nextAttemptAt),
            'updated_at' => $at,
        ]);
    }

    /**
     * The dispatcher wrote a fresh event for this row (AC-116): set
     * `dispatched_at`, and nothing else that matters.
     */
    public function markDispatched(int $id, CarbonImmutable $now): void
    {
        $at = self::at($now);

        $this->update($id, ['dispatched_at' => $at, 'updated_at' => $at]);
    }

    // -- Deletion: the one door, for the retention purge -------------------

    /**
     * Delete the given deliveries, the retention purge's second phase
     * (T-040b B4, C-1). **The one `delete` on `deliveries` in the package**, and
     * `PurgeDeliveriesHandler` is its one caller (a source scan holds both).
     *
     * The caller passes ids it selected `FOR UPDATE` in its own transaction.
     * The status filter is a second line: a `queued` row, or one whose status
     * this version does not know, is never deleted even by a wrong id. Returns
     * how many rows went. `notifications.delivery_id` is `ON DELETE SET NULL`,
     * so no inbox row is deleted or blocks this.
     *
     * @param  list<int>  $ids
     */
    public function deletePurgeable(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->tenant->get()->table('deliveries')
            ->whereIn('id', $ids)
            ->whereIn('status', DeliveryRows::PURGEABLE_STATUSES)
            ->delete();
    }

    // -- Internals --------------------------------------------------------

    /**
     * @param  array<string, mixed>  $values
     */
    private function move(object $row, DeliveryStatus $to, array $values, bool $manualRetry = false, ?Channel $channel = null): void
    {
        DeliveryStateMachine::assertMove(
            DeliveryStatus::from((string) $row->status),
            $to,
            $channel ?? Channel::from((string) $row->channel),
            $manualRetry,
        );

        $this->update((int) $row->id, ['status' => $to->value] + $values);
    }

    private function insert(NewDelivery $new, DeliveryStatus $status, ?NotificationRefusal $reason, ?string $nextAttemptAt, ?string $dispatchedAt, string $at): int
    {
        return (int) $this->tenant->get()->table('deliveries')->insertGetId([
            'ref' => $new->ref,
            'channel' => $new->channel->value,
            'template_key' => $new->templateKey,
            'locale' => $new->locale,
            'category' => $new->category->value,
            'recipient_type' => $new->recipientType->value,
            'recipient_id' => $new->recipientId,
            'recipient' => $new->recipient === null ? null : mb_substr($new->recipient, 0, Limits::ADDRESS),
            'subject' => $new->subject,
            'body' => $new->body,
            'in_app' => $new->inApp === null ? null : self::encodeInApp($new->inApp),
            'provider' => null,
            'status' => $status->value,
            'provider_ref' => null,
            'error_code' => $reason?->value,
            'error' => null,
            'attempts' => 0,
            'idempotency_key' => $new->idempotencyKey,
            'idempotency_key_hash' => $new->idempotencyKeyHash,
            'payload_hash' => $new->payloadHash,
            'source_event_id' => $new->sourceEventId,
            'next_attempt_at' => $nextAttemptAt,
            'last_attempt_at' => null,
            'dispatched_at' => $dispatchedAt,
            'sent_at' => null,
            'delivered_at' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function update(int $id, array $values): void
    {
        $this->tenant->get()->table('deliveries')->where('id', $id)->update($values);
    }

    /**
     * @throws NotificationRefused invalid_transition
     */
    private function assertQueued(object $row): void
    {
        if ((string) $row->status !== DeliveryStatus::Queued->value) {
            throw NotificationRefused::because(
                NotificationRefusal::InvalidTransition,
                'Only a queued delivery can wait for a later attempt.',
                null,
                ['from' => (string) $row->status, 'to' => DeliveryStatus::Queued->value],
            );
        }
    }

    /**
     * The in-app carrier as stored: always an object, so an empty `data` does
     * not come back as the list `[]`.
     *
     * @param  array{priority: string, data: array<string, mixed>|null, action_url: string|null}  $inApp
     */
    private static function encodeInApp(array $inApp): string
    {
        $inApp['data'] = $inApp['data'] === null ? null : ($inApp['data'] === [] ? new stdClass : $inApp['data']);

        return json_encode($inApp, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function at(DateTimeInterface $moment): string
    {
        return $moment->format(RunnerClock::PRECISION);
    }
}
