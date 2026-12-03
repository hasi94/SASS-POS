<?php

use Illuminate\Support\Facades\File;

/*
 * T-047 - the suite names its own memory limit.
 *
 * Without a .env, every application boot makes the framework's env reader raise
 * a warning, PHPUnit keeps each one, and a whole run peaked near 660 MB (measured
 * 2026-12-03 under a 3G limit: 692,060,160 bytes allocated, 624,514,552 in use;
 * an earlier estimate of about 570 MB was rougher and is superseded): over the
 * stock 512M, so `composer test` died after about six minutes with
 * "Allowed memory size of 536870912 bytes exhausted". The limit now lives in
 * phpunit.xml, the one file every test entry point reads.
 *
 * Two things are proved, because each alone is a false comfort. A line in
 * phpunit.xml that PHPUnit never applied would pass a text check, and a value in
 * force that nobody wrote down would pass a runtime check on this machine only.
 */

function testMemoryLimitConfigured(): string
{
    $phpunit = simplexml_load_string((string) File::get(base_path('phpunit.xml')));

    if ($phpunit === false) {
        throw new RuntimeException('phpunit.xml is not well-formed XML');
    }

    $entries = $phpunit->xpath('//php/ini[@name="memory_limit"]');

    if (! is_array($entries) || count($entries) !== 1) {
        throw new RuntimeException('phpunit.xml must name exactly one memory_limit ini entry');
    }

    return (string) $entries[0]['value'];
}

/**
 * A php.ini size ("512M", "3G", "1073741824") in bytes.
 */
function testMemoryLimitBytes(string $size): int
{
    $size = trim($size);
    $number = (int) $size;

    return match (strtoupper(substr($size, -1))) {
        'G' => $number * 1024 * 1024 * 1024,
        'M' => $number * 1024 * 1024,
        'K' => $number * 1024,
        default => $number,
    };
}

it('parses php.ini sizes the way the engine does', function () {
    expect(testMemoryLimitBytes('512M'))->toBe(536870912)
        ->and(testMemoryLimitBytes('3G'))->toBe(3221225472)
        ->and(testMemoryLimitBytes('2048K'))->toBe(2097152)
        ->and(testMemoryLimitBytes('1073741824'))->toBe(1073741824);
});

it('names a finite memory limit well above the stock default in phpunit.xml', function () {
    $bytes = testMemoryLimitBytes(testMemoryLimitConfigured());

    // Finite: -1 would hide a leak instead of failing on it. Above 512M by a
    // wide margin: the suite peaked near 660 MB (2026-12-03) and only grows.
    expect($bytes)->toBeGreaterThanOrEqual(2 * 1024 * 1024 * 1024);
});

it('keeps the memory limit at 4 GiB or less so an absurd value fails', function () {
    // A ceiling that high is no ceiling: a leak would eat the machine before
    // PHP noticed. -1 parses to a negative number and is caught by the floor above.
    expect(testMemoryLimitBytes(testMemoryLimitConfigured()))
        ->toBeLessThanOrEqual(4 * 1024 * 1024 * 1024);
});

it('is the limit actually in force inside the running suite', function () {
    // PHPUnit applies the entry with ini_set() before any test runs, over the
    // command line and php.ini alike, so this holds whatever the machine's own
    // memory_limit is - including the 512M ci.yml sets.
    expect(testMemoryLimitBytes((string) ini_get('memory_limit')))
        ->toBe(testMemoryLimitBytes(testMemoryLimitConfigured()));
});
