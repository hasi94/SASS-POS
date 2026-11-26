<?php

namespace Flexipos\Notifications\Tests\Templates;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Rendering\VariableType;
use Flexipos\Notifications\Templates\TemplateInput;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| Template input (T-040 plan step 6; AC-26 to AC-35, AC-118 template parsing)
|--------------------------------------------------------------------------
|
| Pure datasets. Nothing is trimmed, truncated or coerced, and the stored
| body is the submitted body byte for byte.
*/

function notificationsTemplateRefusalOf(callable $parse): NotificationRefused
{
    try {
        $parse();
    } catch (NotificationRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The input was accepted but should have been refused.');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function notificationsTemplateBody(array $overrides = []): array
{
    return array_merge([
        'key' => 'order.receipt',
        'channel' => 'email',
        'locale' => 'en',
        'subject' => 'Receipt {{ order_no }}',
        'body' => '<p>Hello {{name}}, order {{order_no}}.</p>',
        'variables' => [
            'name' => ['type' => 'string'],
            'order_no' => ['type' => 'number', 'required' => true, 'max_length' => 20],
        ],
    ], $overrides);
}

// ---- the happy path and the defaults (AC-26, AC-32) ----------------------

it('parses a complete create body and normalises the variable defaults', function () {
    $draft = TemplateInput::create(notificationsTemplateBody());

    expect($draft->key)->toBe('order.receipt')
        ->and($draft->channel)->toBe(Channel::Email)
        ->and($draft->locale)->toBe('en')
        ->and($draft->isActive)->toBeTrue()
        ->and($draft->content->subject)->toBe('Receipt {{ order_no }}')
        ->and($draft->content->body)->toBe('<p>Hello {{name}}, order {{order_no}}.</p>')
        ->and($draft->content->variables)->toBe([
            'name' => ['type' => 'string', 'required' => true, 'max_length' => 200],
            'order_no' => ['type' => 'number', 'required' => true, 'max_length' => 20],
        ])
        ->and($draft->content->placeholders)->toBe(['order_no', 'name']);
});

it('defaults a template to active and takes an explicit boolean (D-47, AC-118)', function () {
    expect(TemplateInput::create(notificationsTemplateBody())->isActive)->toBeTrue()
        ->and(TemplateInput::create(notificationsTemplateBody(['is_active' => false]))->isActive)->toBeFalse()
        ->and(fn () => TemplateInput::create(notificationsTemplateBody(['is_active' => 'false'])))->toThrow(NotificationRefused::class);
});

it('refuses an unknown key on create, naming every one', function () {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['plugin_name' => 'x', 'id' => 'y'])));

    expect($refused->context)->toBe(['fields' => ['plugin_name', 'id']]);
});

it('requires every create field except is_active', function (string $missing) {
    $body = notificationsTemplateBody();
    unset($body[$missing]);

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create($body));

    expect($refused->field)->toBe($missing);
})->with(['key', 'channel', 'locale', 'subject', 'body', 'variables']);

// ---- key (AC-27) ------------------------------------------------------------

it('accepts a lower-case dotted key', function (string $key) {
    expect(TemplateInput::create(notificationsTemplateBody(['key' => $key]))->key)->toBe($key);
})->with([
    'dotted with a digit' => ['order.receipt_v2'],
    'single letter' => ['a'],
    'eighty characters' => ['a'.str_repeat('b', 79)],
]);

it('refuses a key that is not exactly ^[a-z][a-z0-9_.]{0,79}$ and never coerces it', function (mixed $key) {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['key' => $key])));

    expect($refused->field)->toBe('key');
})->with([
    'capitalised' => ['Welcome'],
    'trailing space' => ['welcome '],
    'leading space' => [' welcome'],
    'eighty-one characters' => ['a'.str_repeat('b', 80)],
    'leading digit' => ['1abc'],
    'a dash' => ['a-b'],
    'trailing newline, the dollar trap' => ["welcome\n"],
    'empty' => [''],
    'an integer' => [5],
]);

// ---- locale (AC-28) ---------------------------------------------------------

it('accepts a language, with or without an upper-case region', function (string $locale) {
    expect(TemplateInput::create(notificationsTemplateBody(['locale' => $locale]))->locale)->toBe($locale);
})->with([['en'], ['en-GB'], ['si'], ['ta-LK']]);

it('refuses a locale that is not ^[a-z]{2}(-[A-Z]{2})?$', function (mixed $locale) {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['locale' => $locale])));

    expect($refused->field)->toBe('locale');
})->with([['EN'], ['en-gb'], ['eng'], ['en_GB'], ['en-GBR'], ["en\n"], [''], [5]]);

// ---- channel (AC-5, AC-29) --------------------------------------------------

it('accepts every sendable channel', function (string $channel, ?string $subject) {
    $draft = TemplateInput::create(notificationsTemplateBody([
        'channel' => $channel, 'subject' => $subject, 'body' => 'Hello {{name}}', 'variables' => ['name' => ['type' => 'string']],
    ]));

    expect($draft->channel->value)->toBe($channel);
})->with([
    'email' => ['email', 'Hi'],
    'in_app' => ['in_app', 'Hi'],
    'sms' => ['sms', null],
    'whatsapp' => ['whatsapp', null],
    'push' => ['push', null],
]);

it('refuses webhook as channel_not_supported, and anything unknown as validation', function () {
    $webhook = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['channel' => 'webhook'])));
    $unknown = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['channel' => 'fax'])));

    expect($webhook->reason)->toBe(NotificationRefusal::ChannelNotSupported)
        ->and($unknown->reason)->toBe(NotificationRefusal::Validation);
});

// ---- subject (AC-29, AC-30) -------------------------------------------------

it('requires a subject for e-mail and in-app, of 1 to 255 characters', function (string $channel) {
    expect(TemplateInput::create(notificationsTemplateBody(['channel' => $channel, 'subject' => str_repeat('s', 255)]))->content->subject)
        ->toBe(str_repeat('s', 255));

    foreach ([null, '', str_repeat('s', 256), "Line\r\nBreak", "Bell\x07", 5] as $bad) {
        $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['channel' => $channel, 'subject' => $bad])));

        expect($refused->field)->toBe('subject');
    }
})->with([['email'], ['in_app']]);

it('refuses a subject on sms, whatsapp and push as subject_not_supported', function (string $channel) {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['channel' => $channel, 'subject' => 'x'])));

    expect($refused->reason)->toBe(NotificationRefusal::SubjectNotSupported)
        ->and($refused->field)->toBe('subject');
})->with([['sms'], ['whatsapp'], ['push']]);

it('stores a null subject when a subject-less channel omits it', function () {
    $body = notificationsTemplateBody(['channel' => 'sms']);
    unset($body['subject']);

    expect(TemplateInput::create($body)->content->subject)->toBeNull();
});

it('counts a multi-byte subject in characters', function () {
    $subject = str_repeat('é', 255);

    expect(TemplateInput::create(notificationsTemplateBody(['subject' => $subject]))->content->subject)->toBe($subject);
});

// ---- body (AC-31) -----------------------------------------------------------

it('accepts a body of 20,000 characters and refuses 20,001', function () {
    $ok = str_repeat('b', 20000);

    expect(TemplateInput::create(notificationsTemplateBody(['body' => $ok]))->content->body)->toBe($ok);

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['body' => str_repeat('b', 20001)])));

    expect($refused->field)->toBe('body');
});

it('caps an sms or whatsapp body at 1,600 characters', function (string $channel) {
    $base = ['channel' => $channel, 'subject' => null, 'variables' => []];

    expect(TemplateInput::create(notificationsTemplateBody($base + ['body' => str_repeat('b', 1600)]))->content->body)->toBe(str_repeat('b', 1600));

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody($base + ['body' => str_repeat('b', 1601)])));

    expect($refused->field)->toBe('body');
})->with([['sms'], ['whatsapp']]);

it('lets push and e-mail exceed 1,600 characters', function () {
    $long = str_repeat('b', 5000);

    expect(TemplateInput::create(notificationsTemplateBody(['channel' => 'push', 'subject' => null, 'body' => $long, 'variables' => []]))->content->body)->toBe($long);
});

it('refuses a body that is blank after trimming, holds a NUL or is not UTF-8', function (mixed $body) {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['body' => $body, 'variables' => []])));

    expect($refused->field)->toBe('body');
})->with([
    'empty' => [''],
    'spaces only' => ['   '],
    'whitespace and newlines' => [" \n\t "],
    'a no-break space only' => ["\u{00A0}"],
    'a NUL' => ["Hello\0 there"],
    'invalid UTF-8' => ["Hello \xC3\x28"],
    'an integer' => [5],
    'null' => [null],
]);

it('stores the body byte for byte: surrounding whitespace and newlines survive', function () {
    $body = "  \n<p>Hi</p>\r\n\t ";

    expect(TemplateInput::create(notificationsTemplateBody(['subject' => 'x', 'body' => $body, 'variables' => []]))->content->body)->toBe($body);
});

// ---- variables (AC-32) ------------------------------------------------------

it('accepts all four variable types and fills max_length and required', function () {
    $draft = TemplateInput::create(notificationsTemplateBody([
        'body' => 'x',
        'subject' => 'x',
        'variables' => [
            's' => ['type' => 'string'],
            'n' => ['type' => 'number'],
            'd' => ['type' => 'date', 'required' => false],
            'u' => ['type' => 'url', 'max_length' => 500],
        ],
    ]));

    expect(array_map(static fn (array $v): string => $v['type'], $draft->content->variables))
        ->toBe(['s' => 'string', 'n' => 'number', 'd' => 'date', 'u' => 'url'])
        ->and($draft->content->variables['d']['required'])->toBeFalse()
        ->and($draft->content->variables['u']['max_length'])->toBe(500)
        ->and($draft->content->variables['s']['max_length'])->toBe(200);
});

it('accepts 30 variables and refuses 31', function () {
    $thirty = [];

    foreach (range(1, 30) as $i) {
        $thirty['v'.$i] = ['type' => 'string'];
    }

    $ok = TemplateInput::create(notificationsTemplateBody(['subject' => 'x', 'body' => 'x', 'variables' => $thirty]));

    expect($ok->content->variables)->toHaveCount(30);

    $thirty['v31'] = ['type' => 'string'];

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['subject' => 'x', 'body' => 'x', 'variables' => $thirty])));

    expect($refused->field)->toBe('variables');
});

it('refuses a variables map that is malformed', function (mixed $variables) {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody(['subject' => 'x', 'body' => 'x', 'variables' => $variables])));

    expect($refused->field)->toBe('variables');
})->with([
    'a name starting with a digit' => [['1a' => ['type' => 'string']]],
    'an upper-case name' => [['Name' => ['type' => 'string']]],
    'an unknown type' => [['a' => ['type' => 'money']]],
    'a missing type' => [['a' => ['required' => true]]],
    'max_length zero' => [['a' => ['type' => 'string', 'max_length' => 0]]],
    'max_length 1001' => [['a' => ['type' => 'string', 'max_length' => 1001]]],
    'max_length a string' => [['a' => ['type' => 'string', 'max_length' => '5']]],
    'required as a string' => [['a' => ['type' => 'string', 'required' => 'yes']]],
    'an unknown inner key' => [['a' => ['type' => 'string', 'default' => 'x']]],
    'an entry that is not an object' => [['a' => 'string']],
    'a list instead of an object' => [[['type' => 'string']]],
    'a string' => ['name'],
    'null' => [null],
]);

it('accepts max_length at both ends of its range', function () {
    $draft = TemplateInput::create(notificationsTemplateBody([
        'subject' => 'x', 'body' => 'x',
        'variables' => ['a' => ['type' => 'string', 'max_length' => 1], 'b' => ['type' => 'url', 'max_length' => 1000]],
    ]));

    expect($draft->content->variables['a']['max_length'])->toBe(1)
        ->and($draft->content->variables['b']['max_length'])->toBe(1000);
});

it('knows the four variable types', function () {
    expect(array_map(static fn (VariableType $type): string => $type->value, VariableType::cases()))
        ->toBe(['string', 'number', 'date', 'url']);
});

// ---- placeholders against declarations (AC-33, AC-34) ----------------------

it('refuses a malformed placeholder in the subject or the body, with the position', function (string $field, string $text) {
    $overrides = $field === 'subject'
        ? ['subject' => $text, 'body' => 'fine', 'variables' => []]
        : ['subject' => 'fine', 'body' => $text, 'variables' => []];

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody($overrides)));

    expect($refused->reason)->toBe(NotificationRefusal::MalformedPlaceholder)
        ->and($refused->field)->toBe($field)
        ->and($refused->context)->toHaveKey('byte_offset');
})->with([
    'subject triple' => ['subject', '{{{x}}}'],
    'body section' => ['body', 'a {{#x}} b'],
    'body dotted' => ['body', '{{a.b}}'],
    'body stray close' => ['body', 'x}}'],
    'body nested css' => ['body', '@media{a{b:c}}'],
]);

it('refuses an undeclared placeholder, naming every one, from either field', function () {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::create(notificationsTemplateBody([
        'subject' => 'Hi {{ghost}}',
        'body' => '{{name}} {{spectre}} {{ghost}}',
        'variables' => ['name' => ['type' => 'string']],
    ])));

    expect($refused->reason)->toBe(NotificationRefusal::UndeclaredVariable)
        ->and($refused->context)->toBe(['names' => ['ghost', 'spectre']]);
});

it('allows a declared variable that no placeholder uses', function () {
    $draft = TemplateInput::create(notificationsTemplateBody([
        'subject' => 'x', 'body' => 'plain',
        'variables' => ['unused' => ['type' => 'string']],
    ]));

    expect($draft->content->placeholders)->toBe([])
        ->and($draft->content->variables)->toHaveKey('unused');
});

it('reads a placeholder written with inner spaces as its name', function () {
    $draft = TemplateInput::create(notificationsTemplateBody(['subject' => '{{ name }}', 'body' => '{{   name }}']));

    expect($draft->content->placeholders)->toBe(['name']);
});

// ---- update (AC-35, AC-118) -------------------------------------------------

/**
 * @return array{0: Channel, 1: ?string, 2: string, 3: array<string, array{type: string, required: bool, max_length: int}>}
 */
function notificationsStoredTemplate(): array
{
    return [
        Channel::Email,
        'Receipt {{order_no}}',
        'Hello {{name}}',
        [
            'name' => ['type' => 'string', 'required' => true, 'max_length' => 200],
            'order_no' => ['type' => 'number', 'required' => true, 'max_length' => 200],
        ],
    ];
}

it('re-validates the stored values plus the supplied ones', function () {
    [$channel, $subject, $text, $variables] = notificationsStoredTemplate();

    $content = TemplateInput::update(['body' => 'New {{name}} text'], $channel, $subject, $text, $variables);

    expect($content->body)->toBe('New {{name}} text')
        ->and($content->subject)->toBe('Receipt {{order_no}}')
        ->and($content->variables)->toBe($variables)
        ->and($content->placeholders)->toBe(['order_no', 'name']);
});

it('refuses an update whose new body uses a variable the stored map does not declare', function () {
    [$channel, $subject, $text, $variables] = notificationsStoredTemplate();

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::update(['body' => '{{ghost}}'], $channel, $subject, $text, $variables));

    expect($refused->reason)->toBe(NotificationRefusal::UndeclaredVariable)
        ->and($refused->context)->toBe(['names' => ['ghost']]);
});

it('refuses an update that removes a declaration a stored placeholder still uses', function () {
    [$channel, $subject, $text] = notificationsStoredTemplate();

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::update(
        ['variables' => ['name' => ['type' => 'string']]],
        $channel,
        $subject,
        $text,
        ['name' => ['type' => 'string', 'required' => true, 'max_length' => 200]],
    ));

    expect($refused->reason)->toBe(NotificationRefusal::UndeclaredVariable)
        ->and($refused->context)->toBe(['names' => ['order_no']]);
});

it('refuses an update that sets a subject on a channel that has none', function () {
    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::update(['subject' => 'x'], Channel::Sms, null, 'Hi', []));

    expect($refused->reason)->toBe(NotificationRefusal::SubjectNotSupported);
});

it('names every immutable key of an update together as not_updatable_here', function () {
    [$channel, $subject, $text, $variables] = notificationsStoredTemplate();

    $body = ['key' => 'x', 'channel' => 'sms', 'locale' => 'fr', 'id' => 'y', 'plugin_name' => 'p', 'created_at' => 't', 'is_active' => true, 'mystery' => 1, 'body' => 'ok'];

    $refused = notificationsTemplateRefusalOf(fn () => TemplateInput::update($body, $channel, $subject, $text, $variables));

    expect($refused->reason)->toBe(NotificationRefusal::NotUpdatableHere)
        ->and($refused->context)->toBe(['fields' => ['key', 'channel', 'locale', 'id', 'plugin_name', 'created_at', 'is_active', 'mystery']]);
});

it('refuses an empty update', function () {
    [$channel, $subject, $text, $variables] = notificationsStoredTemplate();

    expect(fn () => TemplateInput::update([], $channel, $subject, $text, $variables))->toThrow(NotificationRefused::class);
});
