<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Settings;

use Flexipos\Contracts\Organization\EffectiveSettings;
use Flexipos\Payroll\Settings\PayrollSettings;
use Flexipos\Payroll\Settings\RoundingPlacesReader;
use LogicException;

/*
|--------------------------------------------------------------------------
| T-050 step I2 - RoundingPlacesReader (AC-6 T-050 half, AC-58.a, D-46,
| plan Ruling 3)
|--------------------------------------------------------------------------
|
| One call of the settings contract per read, at company scope, never cached;
| an absent or null key takes the declared default; a stored value of the
| wrong type or range fails closed and names the key, never the value.
*/

/**
 * A settings contract double that answers a fixed map and counts its calls.
 */
final class RprSettings implements EffectiveSettings
{
    /** @var list<array{keys: list<string>, branch: ?string, terminal: ?string}> */
    public array $calls = [];

    /** @param array<string, mixed> $answer */
    public function __construct(public array $answer) {}

    public function valuesAt(array $keys, ?string $branchId, ?string $terminalId): array
    {
        $this->calls[] = ['keys' => $keys, 'branch' => $branchId, 'terminal' => $terminalId];

        return $this->answer;
    }
}

/**
 * @param  array<string, mixed>  $answer
 */
function rprSettings(array $answer): RprSettings
{
    return new RprSettings($answer);
}

it('takes the declared default of 2 when the key is absent from the answer', function () {
    expect((new RoundingPlacesReader(rprSettings([])))->read())->toBe(2)
        ->and(PayrollSettings::DEFAULT_ROUNDING_PLACES)->toBe(2);
});

it('takes the declared default when the stored value is null', function () {
    expect((new RoundingPlacesReader(rprSettings([PayrollSettings::ROUNDING_PLACES => null])))->read())->toBe(2);
});

it('returns the stored value at both ends of the range', function (int $stored) {
    expect((new RoundingPlacesReader(rprSettings([PayrollSettings::ROUNDING_PLACES => $stored])))->read())->toBe($stored);
})->with([[0], [1], [3], [4]]);

it('fails closed on a stored value of the wrong type or range, naming the key and never the value (AC-58.a)', function (mixed $stored) {
    $reader = new RoundingPlacesReader(rprSettings([PayrollSettings::ROUNDING_PLACES => $stored]));

    try {
        $reader->read();
        $message = null;
    } catch (LogicException $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toBeNull()
        ->and($message)->toContain('payroll.rounding_places')
        ->and($message)->not->toContain('987')
        ->and($message)->not->toContain('2.5');
})->with([
    'five' => [5],
    'negative' => [-1],
    'numeric string' => ['2'],
    'float' => [2.5],
    'boolean' => [true],
    'sentinel' => [987],
]);

it('makes exactly one contract call per read, company scope, with the one key (AC-58.a)', function () {
    $settings = rprSettings([PayrollSettings::ROUNDING_PLACES => 3]);

    (new RoundingPlacesReader($settings))->read();

    expect($settings->calls)->toBe([['keys' => ['payroll.rounding_places'], 'branch' => null, 'terminal' => null]]);
});

it('never caches: two reads are two calls and a changed answer is seen (T-014 Ruling 15)', function () {
    $settings = rprSettings([PayrollSettings::ROUNDING_PLACES => 3]);
    $reader = new RoundingPlacesReader($settings);

    $first = $reader->read();
    $settings->answer = [PayrollSettings::ROUNDING_PLACES => 1];
    $second = $reader->read();

    expect($settings->calls)->toHaveCount(2)
        ->and([$first, $second])->toBe([3, 1]);
});
