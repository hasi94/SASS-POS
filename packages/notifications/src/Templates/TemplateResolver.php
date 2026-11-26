<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * Finds the template a request renders (T-040 AC-52; plan Ruling 7 step 5).
 *
 * The exact (key, channel, locale) is used. When it is absent and the locale
 * is not `en`, the `en` template is. **An exact template that exists but is
 * inactive is refused `template_inactive` and does not fall back**: switching
 * a French template off must not quietly send the English one. Neither found
 * is `template_not_found`. The read is not locked: the message is rendered
 * once, now, and a template edited a moment later changes nothing about it
 * (AC-47).
 */
final class TemplateResolver
{
    private const DEFAULT_LOCALE = 'en';

    public function __construct(private readonly TemplateRows $rows) {}

    /**
     * @throws NotificationRefused template_not_found, template_inactive
     */
    public function resolve(string $key, Channel $channel, string $locale): object
    {
        $template = $this->rows->byKeyUnlocked($key, $channel->value, $locale);

        if ($template === null && $locale !== self::DEFAULT_LOCALE) {
            $template = $this->rows->byKeyUnlocked($key, $channel->value, self::DEFAULT_LOCALE);
        }

        if ($template === null) {
            throw NotificationRefused::because(NotificationRefusal::TemplateNotFound, 'No template matches this key, channel and locale.', 'template_key');
        }

        if (! (bool) $template->is_active) {
            throw NotificationRefused::because(NotificationRefusal::TemplateInactive, 'The template is switched off.', 'template_key');
        }

        return $template;
    }
}
