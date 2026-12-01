<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListTemplates;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Cursor;
use Flexipos\Notifications\Support\Fields;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\Limits;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Support\PageSize;
use Flexipos\Notifications\Templates\TemplateInput;
use Flexipos\Notifications\Templates\TemplateRows;
use Flexipos\Notifications\Templates\TemplateView;

/**
 * List templates (T-040 plan step 12, AC-37).
 *
 * Authorized first, then every input is validated before a statement runs.
 * The `key` filter is a **prefix** and must itself look like the start of a
 * key (lower case, letters, digits, `_` and `.`), so the characters LIKE
 * treats specially (`%`, and a stray `\`) are refused outright; the one
 * that remains legal, `_`, is escaped by the query so it matches itself.
 * Ordered by key, channel, locale; the page size is refused, never clamped.
 */
final class ListTemplatesHandler
{
    private const FILTERS = ['key', 'channel', 'locale', 'is_active'];

    private const PREFIX = '/\A[a-z0-9_.]{1,'.Limits::TEMPLATE_KEY.'}\z/';

    public function __construct(
        private readonly Authorize $authorize,
        private readonly TemplateRows $rows,
        private readonly NotificationsSettings $settings,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(ListTemplates $query): Page
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::TEMPLATES_VIEW);

        $size = PageSize::resolve($query->limit, $this->settings);
        $after = Cursor::decode($query->cursor, 3);
        $filters = $this->filters($query->filters);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $after === null ? null : [$after[0], $after[1], $after[2]]);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(TemplateView::from(...), $rows),
            $hasMore && $last !== null ? Cursor::encode([(string) $last->key, (string) $last->channel, (string) $last->locale]) : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{key?: string, channel?: string, locale?: string, is_active?: bool}
     *
     * @throws NotificationRefused
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $parsed = [];

        if (array_key_exists('key', $filters)) {
            if (! is_string($filters['key']) || preg_match(self::PREFIX, $filters['key']) !== 1) {
                throw NotificationRefused::validation('key', 'The key filter must be a lower-case key prefix of 1 to '.Limits::TEMPLATE_KEY.' characters.');
            }

            $parsed['key'] = $filters['key'];
        }

        if (array_key_exists('channel', $filters)) {
            $parsed['channel'] = Input::enum($filters['channel'], Channel::class, 'channel')->value;
        }

        if (array_key_exists('locale', $filters)) {
            $parsed['locale'] = TemplateInput::locale($filters['locale']);
        }

        if (array_key_exists('is_active', $filters)) {
            $parsed['is_active'] = Input::flag($filters['is_active'], 'is_active');
        }

        return $parsed;
    }
}
