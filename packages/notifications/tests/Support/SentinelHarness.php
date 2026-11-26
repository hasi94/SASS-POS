<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Contracts\Notifications\NotificationRefused;
use Illuminate\Database\Connection;
use Throwable;

/**
 * The sentinel capture (T-040 plan step 18, AC-19, AC-20; the T-038 AC-59
 * harness shape).
 *
 * A **sentinel** is a clearly fake credential value put through every path
 * that can touch a credential. The harness then looks for it, and for the
 * ciphertext it was stored as, in every place a leak could land:
 *
 * - **tables**: every column of every table the live tenant schema has,
 *   enumerated at scan time, so a table added later is scanned without an
 *   edit. The one column that may hold the ciphertext, `channel_configs.credentials`,
 *   is exempt from the ciphertext needles only; the plaintext is searched
 *   there too;
 * - **log**: every record of the spy logger, any level, context included;
 * - **exception**: the message and refusal context of every throwable an
 *   operation threw, previous ones included;
 * - **result**: every handler result, serialised two ways;
 * - **outbox**: the payload of every outbox row (they are also tables, scanned
 *   separately so a finding names the sink);
 * - **http**: the status, every header and the whole body of every HTTP
 *   response (T-040b B13, AC-20's HTTP half), recorded with
 *   {@see self::recordResponse()}.
 *
 * A scan that finds nothing proves little by itself, so the test pairs it
 * with controls: a deliberate leak into each sink is detected.
 */
final class SentinelHarness
{
    /** @var array<string, string> needle name => needle */
    private array $plaintext = [];

    /** @var array<string, string> needle name => needle */
    private array $ciphertext = [];

    /** @var array<string, true> every distinct ciphertext added, as stored */
    private array $stored = [];

    /** @var list<string> */
    private array $messages = [];

    /** @var list<string> */
    private array $results = [];

    /** @var list<string> */
    private array $responses = [];

    /** How many HTTP responses were recorded. */
    public int $responseCount = 0;

    public readonly SpyLogger $log;

    /** How many operations were refused or failed. */
    public int $thrown = 0;

    public function __construct(public readonly string $secret)
    {
        $this->plaintext = ['plaintext' => $secret, 'base64' => base64_encode($secret)];
        $this->log = new SpyLogger;
    }

    /**
     * Add a ciphertext as it is stored. The whole string is a needle, and so is
     * the encrypted value inside it, so a leak of the part is found as well.
     */
    public function addCiphertext(string $stored): void
    {
        $this->stored[$stored] = true;
        $tag = substr(hash('sha256', $stored), 0, 8);

        $this->ciphertext['ciphertext:'.$tag] = $stored;

        $decoded = base64_decode($stored, true);
        $envelope = $decoded === false ? null : json_decode($decoded, true);

        if (is_array($envelope) && is_string($envelope['value'] ?? null) && $envelope['value'] !== '') {
            $this->ciphertext['ciphertext-value:'.$tag] = $envelope['value'];
        }

        // The same text as a JSON string escapes its slashes, which is how an
        // audit row or an outbox payload would carry it.
        foreach ($this->ciphertext as $name => $needle) {
            $escaped = trim((string) json_encode($needle), '"');

            if ($escaped !== $needle) {
                $this->ciphertext[$name.'(json)'] = $escaped;
            }
        }
    }

    /**
     * How many distinct stored ciphertexts are being looked for.
     */
    public function ciphertextCount(): int
    {
        return count($this->stored);
    }

    /**
     * Run an operation, keep what it returned or threw, and hand the result
     * back (null when it was refused or failed).
     *
     * @param  callable(): mixed  $operation
     */
    public function capture(callable $operation): mixed
    {
        try {
            $result = $operation();
        } catch (Throwable $thrown) {
            $this->thrown++;
            $this->recordThrowable($thrown);

            return null;
        }

        $this->record($result);

        return $result;
    }

    public function record(mixed $result): void
    {
        $this->results[] = (json_encode($result, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '').'|'.print_r($result, true);
    }

    /**
     * Keep one HTTP response whole: its status, every header and its body, as
     * text, so a credential in any of them is found.
     *
     * @param  array<array-key, mixed>  $headers
     */
    public function recordResponse(int $status, array $headers, string $body): void
    {
        $this->responseCount++;
        $this->responses[] = $status."\n".(string) json_encode($headers, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n".$body;
    }

    public function recordThrowable(Throwable $thrown): void
    {
        for ($each = $thrown; $each !== null; $each = $each->getPrevious()) {
            $this->messages[] = $each->getMessage();

            if ($each instanceof NotificationRefused) {
                $this->messages[] = (string) json_encode([$each->field, $each->context], JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }
    }

    /**
     * Look everywhere. Returns what it read, and what it found.
     *
     * @return array{tables: int, columns: int, findings: list<string>}
     */
    public function scan(Connection $connection): array
    {
        $findings = [];

        foreach ($this->sinks() as $sink => $text) {
            foreach ($this->needlesIn($text, true) as $needle) {
                $findings[] = "{$sink}: {$needle}";
            }
        }

        $tables = 0;
        $columns = 0;
        $outbox = [];

        foreach ($connection->getSchemaBuilder()->getTableListing(null, false) as $table) {
            $table = (string) $table;
            $tables++;

            foreach ($connection->table($table)->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    $text = is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);

                    foreach ($this->needlesIn($text, ! ($table === 'channel_configs' && $column === 'credentials')) as $needle) {
                        $findings[] = "table {$table}.{$column}: {$needle}";
                    }

                    if ($table === 'outbox_events' && $column === 'payload') {
                        $outbox[] = $text;
                    }
                }
            }

            $columns += count($connection->getSchemaBuilder()->getColumnListing($table));
        }

        foreach ($this->needlesIn(implode("\n", $outbox), true) as $needle) {
            $findings[] = "outbox payload: {$needle}";
        }

        return ['tables' => $tables, 'columns' => $columns, 'findings' => array_values(array_unique($findings))];
    }

    /**
     * @return array<string, string> sink name => everything it captured, as text
     */
    private function sinks(): array
    {
        return [
            'log' => $this->log->dump(),
            'exception' => implode("\n", $this->messages),
            'result' => implode("\n", $this->results),
            'http response' => implode("\n", $this->responses),
        ];
    }

    /**
     * The needles found in a text. The ciphertext needles are skipped for the
     * one column that is allowed to hold the ciphertext.
     *
     * @return list<string>
     */
    private function needlesIn(string $text, bool $withCiphertext): array
    {
        $found = [];
        $needles = $withCiphertext ? $this->plaintext + $this->ciphertext : $this->plaintext;

        foreach ($needles as $name => $needle) {
            if ($needle !== '' && str_contains($text, $needle)) {
                $found[] = $name;
            }
        }

        return $found;
    }
}
