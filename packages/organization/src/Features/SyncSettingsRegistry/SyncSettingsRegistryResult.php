<?php

declare(strict_types=1);

namespace Flexipos\Organization\Features\SyncSettingsRegistry;

/**
 * What a settings registry sync did, by key (T-041 plan Ruling 6).
 *
 * `refused` is the list the contract returns: a key another module owns, a key
 * two providers declare differently, or a declaration whose default fails its
 * own rules. A refused key is left exactly as it was.
 */
final readonly class SyncSettingsRegistryResult
{
    /**
     * @param  list<string>  $inserted
     * @param  list<string>  $updated
     * @param  list<string>  $unchanged
     * @param  list<string>  $refused
     */
    public function __construct(
        public array $inserted,
        public array $updated,
        public array $unchanged,
        public array $refused,
    ) {}
}
