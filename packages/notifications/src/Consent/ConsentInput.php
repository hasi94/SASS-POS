<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Consent;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Support\Fields;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\Limits;

/**
 * Pure parsing of a consent record body (T-040 plan step 13, AC-61).
 *
 * No database and no container. `recorded_by` is not a body field: it is the
 * actor, and a body that names it is refused with the rest of the keys it
 * does not own. Nothing is trimmed, truncated or coerced.
 */
final class ConsentInput
{
    /** @var list<string> */
    public const FIELDS = ['channel', 'category', 'status', 'source', 'note'];

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws NotificationRefused
     */
    public static function parse(array $body): ConsentDraft
    {
        Fields::only($body, self::FIELDS);

        $channel = Input::enum($body['channel'] ?? null, Channel::class, 'channel');

        if (! in_array($channel, ConsentPolicy::consentChannels(), true)) {
            throw NotificationRefused::validation('channel', 'A consent is recorded for e-mail, SMS, WhatsApp or push only.');
        }

        $category = Input::enum($body['category'] ?? null, Category::class, 'category');

        if (! in_array($category, ConsentPolicy::consentCategories(), true)) {
            throw NotificationRefused::validation('category', 'A consent is recorded for the transactional or the marketing category only.');
        }

        return new ConsentDraft(
            $channel,
            $category,
            Input::enum($body['status'] ?? null, ConsentStatus::class, 'status'),
            Input::string($body['source'] ?? null, 1, Limits::SOURCE, 'source'),
            array_key_exists('note', $body) && $body['note'] !== null
                ? Input::string($body['note'], 1, Limits::NOTE, 'note')
                : null,
        );
    }
}
