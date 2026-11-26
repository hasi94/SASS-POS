<?php

namespace Flexipos\Notifications\Tests\Templates;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Templates\TemplateSyntax;
use Flexipos\Notifications\Templates\TemplateToken;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| The template language (T-040 plan step 6, Ruling 10; AC-33, AC-34 parsing)
|--------------------------------------------------------------------------
|
| Pure. The only construct is `{{name}}`, with optional spaces. Anything else
| that uses a double brace is refused with the position of the first one.
*/

function notificationsSyntaxRefusalOf(string $text): NotificationRefused
{
    try {
        TemplateSyntax::parse($text);
    } catch (NotificationRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The template was accepted but should have been refused.');
}

/**
 * @return list<string>
 */
function notificationsTokenShapes(string $text): array
{
    return array_map(
        static fn (TemplateToken $token): string => ($token->isPlaceholder() ? 'P:' : 'T:').$token->value,
        TemplateSyntax::parse($text),
    );
}

it('splits a template into text and placeholders, in order', function () {
    expect(notificationsTokenShapes('Hi {{ name }}, your {{order_no}} is ready.'))
        ->toBe(['T:Hi ', 'P:name', 'T:, your ', 'P:order_no', 'T: is ready.']);
});

it('accepts spaces inside the braces, and adjacent placeholders', function () {
    expect(notificationsTokenShapes('{{a}}{{  b  }}'))->toBe(['P:a', 'P:b'])
        ->and(notificationsTokenShapes('{{ name }}'))->toBe(['P:name']);
});

it('leaves a single brace alone, and returns plain text as one token', function () {
    expect(notificationsTokenShapes('{ single } and { also }'))->toBe(['T:{ single } and { also }'])
        ->and(notificationsTokenShapes(''))->toBe([])
        ->and(notificationsTokenShapes('no braces at all'))->toBe(['T:no braces at all']);
});

it('refuses every other use of a double brace as malformed_placeholder (AC-33)', function (string $text, int $byteOffset) {
    $refused = notificationsSyntaxRefusalOf($text);

    expect($refused->reason)->toBe(NotificationRefusal::MalformedPlaceholder)
        ->and($refused->context['byte_offset'])->toBe($byteOffset)
        ->and($refused->context['char_offset'])->toBe($byteOffset);
})->with([
    'triple braces' => ['{{{x}}}', 0],
    'a section' => ['{{#x}}', 0],
    'a partial' => ['{{>x}}', 0],
    'a dotted name' => ['{{a.b}}', 0],
    'a filter' => ['{{a|f}}', 0],
    'an unclosed opening' => ['{{x', 0],
    'a stray closing' => ['x}}', 1],
    'a closing alone' => ['}}', 0],
    'an empty placeholder' => ['{{}}', 0],
    'a space only' => ['{{ }}', 0],
    'an upper case name' => ['{{Name}}', 0],
    'a leading digit' => ['{{1a}}', 0],
    'a name of 41 characters' => ['{{a'.str_repeat('b', 40).'}}', 0],
    'a later offender after a good placeholder' => ['{{ok}} then {{#bad}}', 12],
    'nested CSS, D-55' => ['@media{a{b:c}}', 12],
    'a name then a stray closing brace' => ['{{x}}}', 0],
]);

it('reports the offset in characters as well as bytes when text before it is multi-byte', function () {
    $refused = notificationsSyntaxRefusalOf('éé{{#x}}');

    expect($refused->context['byte_offset'])->toBe(4)
        ->and($refused->context['char_offset'])->toBe(2);
});

it('lists the distinct placeholder names in first-use order', function () {
    expect(TemplateSyntax::names(TemplateSyntax::parse('{{b}} {{a}} {{b}} {{c}}')))->toBe(['b', 'a', 'c'])
        ->and(TemplateSyntax::names(TemplateSyntax::parse('none')))->toBe([]);
});

it('accepts a name of exactly 40 characters', function () {
    $name = 'a'.str_repeat('b', 39);

    expect(notificationsTokenShapes('{{'.$name.'}}'))->toBe(['P:'.$name]);
});

it('does not read a trailing newline into a name: the anchors are \\A and \\z', function () {
    expect(fn () => TemplateSyntax::parse("{{x\n}}"))->toThrow(NotificationRefused::class);
});

it('checks a name with the exact grammar, so a dot, a dash and a newline cannot slip in', function (string $name, bool $valid) {
    expect(TemplateSyntax::isName($name))->toBe($valid);
})->with([
    'plain' => ['name', true],
    'with digits and underscore' => ['a1_b2', true],
    'a dot' => ['a.b', false],
    'a dash' => ['a-b', false],
    'trailing newline' => ["name\n", false],
    'upper case' => ['Name', false],
    'empty' => ['', false],
    'forty-one characters' => [str_repeat('a', 41), false],
]);
