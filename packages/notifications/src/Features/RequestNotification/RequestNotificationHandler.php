<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RequestNotification;

use Flexipos\Contracts\Events\Outbox;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryReceipt;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\RecipientType;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Consent\ConsentPolicy;
use Flexipos\Notifications\Consent\ConsentRows;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Deliveries\NewDelivery;
use Flexipos\Notifications\Pipeline\DeliveryRequestedEvent;
use Flexipos\Notifications\Recipients\RecipientResolver;
use Flexipos\Notifications\Recipients\RecipientRules;
use Flexipos\Notifications\Rendering\Renderer;
use Flexipos\Notifications\Rendering\VariableRules;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Templates\TemplateResolver;
use Flexipos\Notifications\Templates\TemplateSyntax;
use Flexipos\Notifications\Templates\TemplateView;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Request one notification (T-040 plan Ruling 7, AC-24, AC-47, AC-49 to AC-57,
 * AC-62 to AC-68, AC-81, AC-84, AC-85, AC-114, AC-119).
 *
 * **The order is fixed, and the first failing step decides** (AC-114):
 *
 * 1. the shape of every field (exception, nothing written);
 * 2. the idempotency replay, or `idempotency_key_conflict`;
 * 3. the recipient type, channel and category fit together;
 * 4. the recipient exists and may be messaged;
 * 5. the template;
 * 6. the variables, and the render (so the snapshot is taken once, now);
 * 7. an active channel config, for the outbound channels;
 * 8. consent (customers): a `suppressed` row, returned as a receipt;
 * 9. the address (customers): a `failed` row, returned as a receipt, whether
 *    it is missing (`recipient_address_missing`) or holds a control character
 *    (`recipient_address_invalid`, never stored);
 * 10. otherwise one `queued` row and one outbox row, in the same transaction.
 *
 * Steps 1 to 7 refuse with an exception and write nothing; only steps 8 and 9
 * leave a delivery that is not queued.
 *
 * **No permission key, no actor.** The calling module has already authorised
 * its own action (AC-105); the outbox event is written as the system.
 *
 * **Locks.** None on templates, configs or consents: every read here is
 * advisory, and the attempt re-checks all of them under the delivery's lock
 * (AC-65, AC-73). The idempotency backstop is the unique index on the key
 * digest, which does not depend on the pre-check: two requests with one key
 * that both miss the replay read race on the insert, the loser's insert
 * fails, and it re-reads the holder with a locking read (a plain read under
 * REPEATABLE READ could still show the older snapshot) and answers with it.
 * **What InnoDB does with that race:** the second insert of a digest waits for
 * the first's transaction, then fails with a duplicate-key error if it
 * committed, or proceeds if it rolled back. Several waiters on one digest can
 * deadlock each other (shared lock on the duplicate, then exclusive), and
 * `transaction(..., attempts: 2)` retries the loser, whose replay read then
 * finds the winner. The rule therefore relies on the **unique index plus
 * deadlock retry**, not on any row lock taken here. Not verified on a real
 * engine (no engine).
 *
 * **The retry exists only when this request opens the outermost transaction.**
 * When the caller already holds one, this joins it as a savepoint and Laravel
 * does not retry a nested transaction: a deadlock aborts the caller's whole
 * transaction, the error reaches the caller (as a `DeadlockException`), and
 * the caller must retry its own unit of work. The same `idempotency_key`
 * makes that retry a replay, not a second delivery.
 */
final class RequestNotificationHandler
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly DeliveryRows $rows,
        private readonly DeliveryWriter $writer,
        private readonly TemplateResolver $templates,
        private readonly RecipientResolver $recipients,
        private readonly ChannelConfigRows $configs,
        private readonly ConsentRows $consents,
        private readonly Outbox $outbox,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(RequestNotification $command): DeliveryReceipt
    {
        $parsed = RequestShape::parse($command->request);

        return $this->tenant->get()->transaction(fn (): DeliveryReceipt => $this->process($parsed), 2);
    }

    /**
     * @throws NotificationRefused
     */
    private function process(ParsedRequest $parsed): DeliveryReceipt
    {
        $request = $parsed->request;

        // 2. Replay, before any business check.
        $holder = $this->rows->byKeyHashUnlocked($parsed->idempotencyKeyHash);

        if ($holder !== null) {
            return $this->answerFor($holder, $parsed);
        }

        // 3. Does this kind of recipient fit this channel and category?
        $type = RecipientRules::type($request->recipientType);
        $refusal = RecipientRules::compatibility($type, $parsed->channel, $parsed->category);

        if ($refusal !== null) {
            throw NotificationRefused::because($refusal, 'This recipient cannot receive this channel or category.', $refusal === NotificationRefusal::CategoryNotAllowedForRecipient ? 'category' : 'channel');
        }

        // 4. Does the recipient exist, and may it be messaged?
        $check = $this->recipients->check($type, $request->recipientId, $parsed->category);

        if ($check->refusal !== null) {
            throw NotificationRefused::because($check->refusal, 'The recipient cannot be messaged.', 'recipient_id');
        }

        // 5 and 6. The template, then the one render that becomes the snapshot.
        $template = $this->templates->resolve($request->templateKey, $parsed->channel, $parsed->locale);
        [$subject, $body] = $this->render($template, $parsed->channel, $request->variables);

        // 7. An outbound channel needs an active config. In-app is always on.
        if ($parsed->channel->isOutbound() && $this->configs->activeForChannelUnlocked($parsed->channel->value) === null) {
            throw NotificationRefused::because(NotificationRefusal::ChannelNotConfigured, 'No provider is active for this channel.', 'channel');
        }

        $contact = $check->contact;
        $address = $contact === null ? null : RecipientRules::address($contact, $parsed->channel);

        // An address with a control character is never snapshotted (review S-3).
        $addressInvalid = $address !== null && RecipientRules::addressIsInvalid($address);
        $address = $addressInvalid ? null : $address;

        $new = new NewDelivery(
            strtoupper((string) Str::ulid()),
            $parsed->channel,
            $request->templateKey,
            (string) $template->locale,
            $parsed->category,
            $type,
            $request->recipientId,
            $address,
            $subject,
            $body,
            $parsed->inApp,
            $request->idempotencyKey,
            $parsed->idempotencyKeyHash,
            $parsed->payloadHash,
            $request->sourceEventId,
        );

        $now = $this->clock->now();

        try {
            // 8. Consent, customers only.
            if ($contact !== null) {
                $consent = ConsentPolicy::decide(
                    RecipientType::Customer,
                    $parsed->category,
                    $this->consents->statusUnlocked($contact->id, $parsed->channel->value, $parsed->category->value),
                );

                if ($consent !== null) {
                    $id = $this->writer->createSuppressed($new, $consent, $now);

                    return new DeliveryReceipt($id, DeliveryStatus::Suppressed, $consent->value, false);
                }

                // 9. The address, customers only.
                if ($address === null) {
                    $reason = $addressInvalid ? NotificationRefusal::RecipientAddressInvalid : NotificationRefusal::RecipientAddressMissing;
                    $id = $this->writer->createFailed($new, $reason, $now);

                    return new DeliveryReceipt($id, DeliveryStatus::Failed, $reason->value, false);
                }
            }

            // 10. One queued row and its event, in this transaction.
            $id = $this->writer->createQueued($new, $now);
        } catch (UniqueConstraintViolationException) {
            $holder = $this->rows->byKeyHashForUpdate($parsed->idempotencyKeyHash)
                ?? throw new LogicException('An idempotency digest collided on its unique index and then could not be read.');

            return $this->answerFor($holder, $parsed);
        }

        $this->outbox->record(DeliveryRequestedEvent::for($new->ref, $id));

        return new DeliveryReceipt($id, DeliveryStatus::Queued, null, false);
    }

    /**
     * A key that is already held: the same inputs are a replay of the stored
     * answer, other inputs are a conflict (AC-56). The answer is the
     * delivery's **current** status, and its error code when it is not queued.
     *
     * @throws NotificationRefused idempotency_key_conflict
     */
    private function answerFor(object $holder, ParsedRequest $parsed): DeliveryReceipt
    {
        if ((string) $holder->payload_hash !== $parsed->payloadHash) {
            throw NotificationRefused::because(
                NotificationRefusal::IdempotencyKeyConflict,
                'The idempotency key was already used with different inputs.',
                'idempotency_key',
                ['delivery_id' => (int) $holder->id],
            );
        }

        $status = DeliveryStatus::from((string) $holder->status);

        return new DeliveryReceipt(
            (int) $holder->id,
            $status,
            $status === DeliveryStatus::Queued || $holder->error_code === null ? null : (string) $holder->error_code,
            true,
        );
    }

    /**
     * The rendered subject and body (steps 5 and 6): the variables are
     * checked against the template's declarations, every failing name
     * together, then each field is rendered once.
     *
     * @param  array<array-key, mixed>  $variables
     * @return array{0: ?string, 1: string}
     *
     * @throws NotificationRefused
     */
    private function render(object $template, Channel $channel, array $variables): array
    {
        $values = VariableRules::validate(TemplateView::variables($template->variables), $variables);

        $subject = $template->subject === null
            ? null
            : Renderer::render(TemplateSyntax::parse((string) $template->subject, Renderer::SUBJECT), $values, $channel, Renderer::SUBJECT);

        $body = Renderer::render(TemplateSyntax::parse((string) $template->body, Renderer::BODY), $values, $channel, Renderer::BODY);

        return [$subject, $body];
    }
}
