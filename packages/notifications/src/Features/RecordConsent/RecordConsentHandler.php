<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RecordConsent;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Customers\CustomerContacts;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Consent\ConsentDraft;
use Flexipos\Notifications\Consent\ConsentInput;
use Flexipos\Notifications\Consent\ConsentRows;
use Flexipos\Notifications\Consent\ConsentView;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Record a customer's consent (T-040 plan Ruling 6, step 13, AC-61).
 *
 * One row per (customer, channel, category), mutable: recording the same
 * triple again **updates** it and writes another audit row, so the history
 * lives in `audit_logs`. The customer must exist and be live, asked through
 * the published `CustomerContacts` contract (never the customers table); a
 * merged-away or soft-deleted customer is `recipient_not_found`, and the
 * survivor's consents are its own (AC-119).
 *
 * Order: authorize, parse, then one transaction: the customer check, a
 * locking read of the triple, and either an update or an insert. **The unique
 * index is the backstop** for two records of a new triple at once: the
 * loser's insert fails, the row is re-read under a lock and updated, so the
 * later record wins and both are audited (see {@see ConsentRows} for what a
 * gap lock on an empty range promises).
 */
final class RecordConsentHandler
{
    public const ACTION = 'notifications_consent_recorded';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ConsentRows $rows,
        private readonly CustomerContacts $customers,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(RecordConsent $command): RecordConsentResult
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::CONSENTS_MANAGE);

        $customerId = Input::id($command->customerId, 'customer_id');
        $draft = ConsentInput::parse($command->fields);

        return $this->tenant->get()->transaction(function () use ($command, $customerId, $draft): RecordConsentResult {
            $contact = $this->customers->contactOf($customerId);

            if ($contact === null || ! $contact->live) {
                throw NotificationRefused::because(NotificationRefusal::RecipientNotFound, 'The customer does not exist.', 'customer_id');
            }

            $existing = $this->rows->byTripleForUpdate($customerId, $draft->channel->value, $draft->category->value);
            $id = $existing === null ? strtoupper((string) Str::ulid()) : (string) $existing->id;
            $now = $this->clock->timestamp();

            if ($existing === null) {
                try {
                    $this->rows->insert([
                        'id' => $id,
                        'created_at' => $now,
                        'updated_at' => $now,
                        'customer_id' => $customerId,
                        'channel' => $draft->channel->value,
                        'category' => $draft->category->value,
                        'status' => $draft->status->value,
                        'source' => $draft->source,
                        'note' => $draft->note,
                        'recorded_by' => $command->actorId,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $existing = $this->rows->byTripleForUpdate($customerId, $draft->channel->value, $draft->category->value)
                        ?? throw new LogicException('A consent triple collided on its unique index and then could not be read.');
                    $id = (string) $existing->id;
                }
            }

            if ($existing !== null) {
                $this->update($id, $draft, $command->actorId, $now);
            }

            $after = $this->rows->byTripleForUpdate($customerId, $draft->channel->value, $draft->category->value);

            $this->audit->record(
                NotificationsAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'notification_consent',
                $id,
                $existing === null ? null : ConsentView::from($existing),
                $after === null ? null : ConsentView::from($after),
            );

            return new RecordConsentResult($id);
        }, 2);
    }

    private function update(string $id, ConsentDraft $draft, ?string $actorId, string $now): void
    {
        $this->rows->update($id, [
            'status' => $draft->status->value,
            'source' => $draft->source,
            'note' => $draft->note,
            'recorded_by' => $actorId,
            'updated_at' => $now,
        ]);
    }
}
