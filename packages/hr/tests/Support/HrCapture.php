<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use InvalidArgumentException;

/**
 * Named sinks of captured text, and a scan that reports which sink holds
 * which sentinel (T-038 AC-59).
 *
 * A third copy of the shape `QaPinSinkCaptureTest` and
 * `QaSecretSinkCaptureTest` each carry, deliberately: both live inside
 * collected host test files (requiring either would collect its cases a
 * second time) and a package test may not reach into the host's tests. Like
 * the PIN copy it scans four extra forms of every value: JSON-escaped,
 * URL-encoded both ways, and **reversed**.
 */
final class HrCapture
{
    /**
     * @var array<string, string>
     */
    private array $sinks = [];

    public function add(string $sink, string $text): void
    {
        $this->sinks[$sink] = ($this->sinks[$sink] ?? '')."\n".$text;
    }

    public function text(string $sink): string
    {
        return $this->sinks[$sink] ?? '';
    }

    /**
     * @return list<string>
     */
    public function sinkNames(): array
    {
        $names = array_keys($this->sinks);

        sort($names);

        return $names;
    }

    /**
     * Every form a value can take once a writer has handled it (AC-59 iii).
     *
     * @return list<string>
     */
    public static function forms(string $value): array
    {
        if (strlen($value) < 12) {
            throw new InvalidArgumentException('a sentinel shorter than 12 characters is not a sentinel');
        }

        $escaped = substr((string) json_encode($value), 1, -1);

        return array_values(array_unique([
            $value,
            $escaped,
            rawurlencode($value),
            urlencode($value),
            strrev($value),
        ]));
    }

    /**
     * The labels of the sentinels that appear in one piece of text.
     *
     * @param  array<string, string>  $sentinels  label => value
     * @return list<string>
     */
    public static function labelsIn(string $text, array $sentinels): array
    {
        $labels = [];

        foreach ($sentinels as $label => $value) {
            foreach (self::forms($value) as $form) {
                if (str_contains($text, $form)) {
                    $labels[] = (string) $label;

                    break;
                }
            }
        }

        return $labels;
    }

    /**
     * Which sinks hold which sentinels, as `sink<-label`, sorted.
     *
     * @param  array<string, string>  $sentinels  label => value
     * @param  list<string>|null  $onlySinks
     * @return list<string>
     */
    public function find(array $sentinels, ?array $onlySinks = null): array
    {
        $hits = [];

        foreach ($this->sinks as $sink => $text) {
            if ($onlySinks !== null && ! in_array($sink, $onlySinks, true)) {
                continue;
            }

            foreach (self::labelsIn($text, $sentinels) as $label) {
                $hits[] = $sink.'<-'.$label;
            }
        }

        sort($hits);

        return $hits;
    }
}
