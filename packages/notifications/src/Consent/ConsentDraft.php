<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Consent;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;

/**
 * A parsed consent record (T-040 plan step 13, AC-61): what a staff member
 * said about one customer on one channel in one category.
 */
final readonly class ConsentDraft
{
    public function __construct(
        public Channel $channel,
        public Category $category,
        public ConsentStatus $status,
        public string $source,
        public ?string $note,
    ) {}
}
