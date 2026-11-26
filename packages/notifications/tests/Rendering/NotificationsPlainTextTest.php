<?php

namespace Flexipos\Notifications\Tests\Rendering;

use Flexipos\Notifications\Rendering\PlainText;
use InvalidArgumentException;

/*
|--------------------------------------------------------------------------
| Plain-text cleaning (T-040 plan step 7; AC-42, D-34)
|--------------------------------------------------------------------------
|
| Pure. Control, line-separator and bidirectional characters are removed,
| never escaped, because escaping would corrupt a plain-text message.
*/

it('removes a carriage return and a line feed, so a value cannot add a header or a line', function () {
    expect(PlainText::clean("a\r\nBcc: x@y"))->toBe('aBcc: x@y')
        ->and(PlainText::clean("a\nb"))->toBe('ab')
        ->and(PlainText::clean("a\rb"))->toBe('ab');
});

it('turns a tab into one space', function () {
    expect(PlainText::clean("a\tb"))->toBe('a b')
        ->and(PlainText::clean("\t\t"))->toBe('  ');
});

it('removes every other control character, the NUL, the DEL and the C1 range included', function (string $character) {
    expect(PlainText::clean("a{$character}b"))->toBe('ab');
})->with([
    'NUL' => ["\0"],
    'bell' => ["\x07"],
    'escape' => ["\x1B"],
    'vertical tab' => ["\x0B"],
    'form feed' => ["\x0C"],
    'DEL' => ["\x7F"],
    'a C1 control' => ["\u{0085}"],
]);

it('removes the Unicode line and paragraph separators', function (string $character) {
    expect(PlainText::clean("a{$character}b"))->toBe('ab');
})->with([
    'U+2028' => ["\u{2028}"],
    'U+2029' => ["\u{2029}"],
]);

it('removes every bidirectional override and isolate character', function (string $character) {
    expect(PlainText::clean("a{$character}b"))->toBe('ab');
})->with([
    'U+202A' => ["\u{202A}"],
    'U+202B' => ["\u{202B}"],
    'U+202C' => ["\u{202C}"],
    'U+202D' => ["\u{202D}"],
    'U+202E' => ["\u{202E}"],
    'U+2066' => ["\u{2066}"],
    'U+2067' => ["\u{2067}"],
    'U+2068' => ["\u{2068}"],
    'U+2069' => ["\u{2069}"],
]);

it('keeps the neighbours of the removed ranges', function (string $character) {
    expect(PlainText::clean("a{$character}b"))->toBe("a{$character}b");
})->with([
    'U+2027' => ["\u{2027}"],
    'U+202F, a narrow no-break space' => ["\u{202F}"],
    'U+2065' => ["\u{2065}"],
    'U+206A' => ["\u{206A}"],
    'U+00A0' => ["\u{00A0}"],
    'U+200F, the right-to-left mark' => ["\u{200F}"],
]);

it('does not escape anything: an ampersand and angle brackets stay as they are', function () {
    expect(PlainText::clean('Tom & Jerry <b>"it\'s"</b>'))->toBe('Tom & Jerry <b>"it\'s"</b>');
});

it('keeps ordinary text, spaces and multi-byte characters untouched', function () {
    expect(PlainText::clean('  Hello, Zoë — 你好  '))->toBe('  Hello, Zoë — 你好  ')
        ->and(PlainText::clean(''))->toBe('');
});

it('refuses a string that is not valid UTF-8 rather than guess', function () {
    expect(fn () => PlainText::clean("a\xC3\x28"))->toThrow(InvalidArgumentException::class);
});
