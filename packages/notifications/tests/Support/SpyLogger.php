<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * A logger that keeps every record it is handed, so a test can assert on the
 * exact lines (T-040 plan section 3, AC-8, AC-10).
 */
final class SpyLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    /**
     * @param  mixed  $level
     * @param  array<string, mixed>  $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * Every record flattened to one string, for "this value appears nowhere".
     */
    public function dump(): string
    {
        return json_encode($this->records, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
