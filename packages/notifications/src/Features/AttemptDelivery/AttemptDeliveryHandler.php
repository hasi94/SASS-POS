<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\AttemptDelivery;

use Carbon\CarbonImmutable;
use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\RecipientType;
use Flexipos\Contracts\Notifications\SendOutcome;
use Flexipos\Contracts\Notifications\SendResult;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Consent\ConsentPolicy;
use Flexipos\Notifications\Consent\ConsentRows;
use Flexipos\Notifications\Deliveries\Backoff;
use Flexipos\Notifications\Deliveries\DailyLimit;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Drivers\DriverRegistry;
use Flexipos\Notifications\Drivers\InAppWriter;
use Flexipos\Notifications\Recipients\RecipientResolver;
use Flexipos\Notifications\Rendering\Masking;
use Flexipos\Notifications\Support\Limits;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\TenantConnection;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Attempt one delivery (T-040 plan Ruling 8; AC-7, AC-10, AC-11, AC-21, AC-24,
 * AC-58, AC-65 to AC-67, AC-70 to AC-78, AC-81, AC-83, AC-86).
 *
 * Everything runs in **one transaction** that starts by locking the delivery
 * row, so every rule is evaluated on the locked values and two workers on one
 * delivery leave one driver call (AC-72). Steps, in order:
 *
 * 1. lock the delivery. Missing (purged): log at info, stop. Not `queued`, or
 *    not yet due: change nothing (AC-58);
 * 2. re-check, in this order, the recipient (`failed`), consent (`suppressed`)
 *    and, for an outbound channel, the active config (`failed`). None of the
 *    three counts an attempt (AC-73);
 * 3. in-app: write the inbox row, mark `delivered` (AC-83);
 * 4. outbound: the daily limit (defer, no attempt counted, AC-77), the driver,
 *    the credentials; the driver is called inside a `try/catch (Throwable)`;
 * 5. apply the driver's outcome through `DeliveryWriter` (AC-74 to AC-76).
 *
 * **Locks, in the one global order**: the delivery row, then the channel's
 * active config row, then inserts. The delivery is read by primary key, so it
 * is one record lock; the config read is a locking read of the rows with
 * `channel = ? and is_active = 1`, which on InnoDB locks the matching index
 * range (the unique `active_channel` index holds at most one active row per
 * channel), so two attempts on one channel serialise on the config, never
 * deadlock against a path that took the config first (none does). The rule
 * relies on **row locks and the fixed order**, not on a unique index. Not
 * verified on a real engine (no engine).
 *
 * **No deadlock retry here, unlike the write slices.** The driver call is
 * inside the transaction (D-19, AC-78); retrying a transaction after a
 * deadlock would call the driver a second time, so a deadlock is left to the
 * event bus to redeliver, which is the same at-least-once the contract
 * already states. `log` and `null` have no side effect, which is why the
 * driver may run inside the lock at all (Risk 2 for a real provider).
 *
 * **Nothing here throws for a business outcome**: the consumer acknowledges
 * every {@see AttemptOutcome}. Only an infrastructure error propagates.
 */
final class AttemptDeliveryHandler
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly DeliveryRows $rows,
        private readonly DeliveryWriter $writer,
        private readonly RecipientResolver $recipients,
        private readonly ConsentRows $consents,
        private readonly ChannelConfigRows $configs,
        private readonly DriverRegistry $drivers,
        private readonly CredentialVault $vault,
        private readonly InAppWriter $inApp,
        private readonly NotificationsSettings $settings,
        private readonly RunnerClock $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(AttemptDelivery $command): AttemptOutcome
    {
        return $this->tenant->get()->transaction(fn (): AttemptOutcome => $this->attempt($command->deliveryId), 1);
    }

    private function attempt(int $deliveryId): AttemptOutcome
    {
        $row = $this->rows->forUpdate($deliveryId);

        if ($row === null) {
            $this->logger->info('A delivery event named a delivery that no longer exists; acknowledged.', ['delivery_id' => $deliveryId]);

            return AttemptOutcome::NotFound;
        }

        $now = $this->clock->now();

        if ((string) $row->status !== 'queued' || $row->next_attempt_at === null || new CarbonImmutable((string) $row->next_attempt_at, 'UTC') > $now) {
            return AttemptOutcome::NotDue;
        }

        // A stored value this version cannot read can never succeed: fail the row
        // for good (in this same transaction, which commits) instead of throwing on
        // every redispatch forever.
        $channel = Channel::tryFrom((string) $row->channel);

        if ($channel === null) {
            return $this->corrupt($row, 'channel', $now);
        }

        $type = RecipientType::tryFrom((string) $row->recipient_type);

        if ($type === null) {
            return $this->corrupt($row, 'recipient type', $now);
        }

        $category = Category::tryFrom((string) $row->category);

        if ($category === null) {
            return $this->corrupt($row, 'category', $now);
        }

        // 2a. The recipient, again (AC-73).
        $check = $this->recipients->check($type, (string) $row->recipient_id, $category);

        if ($check->refusal !== null) {
            $this->writer->markFailed($row, $check->refusal->value, null, false, null, $now);

            return AttemptOutcome::Failed;
        }

        // 2b. Consent, again; the read after the delivery's own lock is the one that decides (AC-65).
        $consent = ConsentPolicy::decide(
            $type,
            $category,
            $type === RecipientType::Customer
                ? $this->consents->statusUnlocked((string) $row->recipient_id, $channel->value, $category->value)
                : null,
        );

        if ($consent !== null) {
            $this->writer->markSuppressed($row, $consent, $now);

            return AttemptOutcome::Suppressed;
        }

        if ($channel === Channel::InApp) {
            $this->inApp->write($row, $now);
            $this->writer->markDelivered($row, $now);

            return AttemptOutcome::Delivered;
        }

        return $this->send($row, $channel, $now);
    }

    private function send(object $row, Channel $channel, CarbonImmutable $now): AttemptOutcome
    {
        // 2c. The active config for the channel, locked (AC-24).
        $config = $this->configs->activeHolderForUpdate($channel->value);

        if ($config === null) {
            $this->writer->markFailed($row, NotificationRefusal::ChannelNotConfigured->value, null, false, null, $now);

            return AttemptOutcome::Failed;
        }

        $provider = (string) $config->provider;

        // 4a. The daily limit. The reset is data, not a write: a counter whose
        // date is not today's UTC date reads as zero (`DailyLimit`), and the next
        // accepted send writes today's date with a count of one (AC-77).
        $sentToday = (int) $config->sent_today;
        $sentDate = $config->sent_today_date === null ? null : (string) $config->sent_today_date;

        if (DailyLimit::reached($config->daily_limit === null ? null : (int) $config->daily_limit, $sentToday, $sentDate, $now)) {
            $this->writer->defer($row, DailyLimit::nextReset($now), $now);

            return AttemptOutcome::Deferred;
        }

        // 4b. The driver, then the credentials. Neither failure counts an attempt.
        try {
            $driver = $this->drivers->resolve($channel, $provider);
        } catch (LogicException) {
            // A duplicate pair, or a declared class that is not a driver: the same on every attempt.
            return $this->corrupt($row, 'driver registry entry', $now);
        }

        if ($driver === null) {
            $this->writer->markFailed($row, NotificationRefusal::DriverNotRegistered->value, null, false, $provider, $now);

            return AttemptOutcome::Failed;
        }

        try {
            $credentials = $config->credentials === null ? new DriverCredentials([]) : $this->vault->open((string) $config->credentials);
        } catch (NotificationRefused $refused) {
            $this->writer->markFailed($row, $refused->reason->value, null, false, $provider, $now);

            return AttemptOutcome::Failed;
        }

        $address = $row->recipient === null ? null : (string) $row->recipient;

        if ($address === null) {
            $this->writer->markFailed($row, NotificationRefusal::RecipientAddressMissing->value, null, false, $provider, $now);

            return AttemptOutcome::Failed;
        }

        // The retry limits are read, and validated, before the driver runs: a bad
        // value must refuse the attempt while nothing has been sent, never after
        // the driver call has rolled back uncounted (the message would go again).
        $limits = $this->settings->retryLimits();

        // 5. The call, inside the lock; any Throwable is a transient failure.
        $message = new OutboundMessage(
            (string) $row->id,
            (string) $row->template_key,
            $address,
            $row->subject === null ? null : (string) $row->subject,
            (string) $row->body,
            $config->from_address === null ? null : (string) $config->from_address,
        );

        try {
            $result = $driver->send($message, $credentials);
        } catch (Throwable $thrown) {
            $result = SendResult::transient(NotificationRefusal::DriverError->value, $thrown->getMessage());
        }

        return $this->apply($row, $config, $provider, $result, $credentials, $address, $sentToday, $sentDate, $limits, $now);
    }

    /**
     * @param  array{max_attempts: int, backoff_base_seconds: int, backoff_cap_seconds: int}  $limits
     */
    private function apply(object $row, object $config, string $provider, SendResult $result, DriverCredentials $credentials, string $address, int $sentToday, ?string $sentDate, array $limits, CarbonImmutable $now): AttemptOutcome
    {
        if ($result->outcome === SendOutcome::Accepted) {
            $this->writer->markSent($row, $provider, $result->providerRef === null ? null : $this->safe($result->providerRef, $credentials, $address), $now);

            $this->configs->update((string) $config->id, DailyLimit::afterSend($sentToday, $sentDate, $now) + ['updated_at' => $now->format(RunnerClock::PRECISION)]);

            return AttemptOutcome::Sent;
        }

        $code = mb_substr($this->safe((string) $result->errorCode, $credentials, $address), 0, Limits::ERROR_CODE);
        $error = $result->errorMessage === null ? null : $this->safe($result->errorMessage, $credentials, $address);
        $error = $error === '' ? null : $error;

        if ($result->outcome === SendOutcome::PermanentFailure) {
            $this->writer->markFailed($row, $code, $error, true, $provider, $now);

            return AttemptOutcome::Failed;
        }

        $attempts = (int) $row->attempts + 1;
        if (Backoff::exhausted($attempts, $limits['max_attempts'])) {
            $this->writer->markFailed($row, NotificationRefusal::MaxAttemptsExceeded->value, $code, true, $provider, $now);

            return AttemptOutcome::Failed;
        }

        $this->writer->scheduleRetry(
            $row,
            $code,
            $error,
            $provider,
            Backoff::nextAt($now, $attempts, $limits['backoff_base_seconds'], $limits['backoff_cap_seconds']),
            $now,
        );

        return AttemptOutcome::RetryScheduled;
    }

    private function corrupt(object $row, string $part, CarbonImmutable $now): AttemptOutcome
    {
        $this->writer->markCorrupt($row, $part, $now);
        $this->logger->warning('A delivery holds data this version cannot read; marked failed.', ['delivery_id' => (int) $row->id, 'part' => $part]);

        return AttemptOutcome::Failed;
    }

    /**
     * A driver's text made safe to store (AC-10, AC-81): every credential value
     * is replaced first and the result is cut to 500 characters, then the
     * recipient's address is replaced by its masked form, because a provider
     * often echoes the address it refused, and the delivery read without the
     * content permission masks it.
     */
    private function safe(string $text, DriverCredentials $credentials, string $address): string
    {
        $text = $this->vault->redact($text, $credentials);

        return $address === '' ? $text : str_replace($address, (string) Masking::address($address), $text);
    }
}
