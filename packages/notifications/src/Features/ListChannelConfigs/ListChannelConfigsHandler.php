<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListChannelConfigs;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\ChannelConfigView;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Cursor;
use Flexipos\Notifications\Support\Fields;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Support\PageSize;

/**
 * List channel configs (T-040 plan Ruling 5, step 11, AC-20, AC-104).
 *
 * Authorized first, then every input is validated before a statement runs:
 * the page size (refused, never clamped), the cursor, and each filter with
 * the same strict parsers a write uses, so `Email` is refused here exactly as
 * it is on a create (AC-13). Ordered by channel then provider; every row is
 * the one projection, so no credential, ciphertext included, can be listed.
 */
final class ListChannelConfigsHandler
{
    private const FILTERS = ['channel', 'is_active'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly ChannelConfigRows $rows,
        private readonly NotificationsSettings $settings,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(ListChannelConfigs $query): Page
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::CHANNELS_VIEW);

        $size = PageSize::resolve($query->limit, $this->settings);
        $after = Cursor::decode($query->cursor, 2);
        $filters = $this->filters($query->filters);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $after === null ? null : [$after[0], $after[1]]);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(ChannelConfigView::from(...), $rows),
            $hasMore && $last !== null ? Cursor::encode([(string) $last->channel, (string) $last->provider]) : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{channel?: string, is_active?: bool}
     *
     * @throws NotificationRefused
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $parsed = [];

        if (array_key_exists('channel', $filters)) {
            $parsed['channel'] = Input::enum($filters['channel'], Channel::class, 'channel')->value;
        }

        if (array_key_exists('is_active', $filters)) {
            $parsed['is_active'] = Input::flag($filters['is_active'], 'is_active');
        }

        return $parsed;
    }
}
