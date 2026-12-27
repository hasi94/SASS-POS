<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Channels;

use SensitiveParameter;

/**
 * A parsed update body for a channel config (T-040 plan step 5, AC-22).
 *
 * `changes` holds only the columns the body named (`from_address`,
 * `settings`, `daily_limit`), each already validated, so an omitted field is
 * left alone and an explicit null clears it. Credentials are write-only and
 * handled apart: `credentialsGiven` tells an omitted key from an explicit
 * null, which clears them, and `credentials` is carried raw until the handler
 * checks it against the driver's declared fields.
 */
final readonly class ChannelConfigPatch
{
    /**
     * @param  array<string, mixed>  $changes
     */
    public function __construct(
        public array $changes,
        public bool $credentialsGiven,
        #[SensitiveParameter] public mixed $credentials,
    ) {}
}
