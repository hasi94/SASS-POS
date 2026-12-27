<?php

namespace Flexipos\Notifications\Tests\Rendering;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Rendering\Renderer;
use Flexipos\Notifications\Templates\TemplateSyntax;
use InvalidArgumentException;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| Rendering (T-040 plan step 7, Ruling 10; AC-41 to AC-46, AC-48)
|--------------------------------------------------------------------------
|
| Pure. The template text is trusted and emitted as written; only values are
| untrusted, and they are escaped or cleaned exactly once, in one pass.
*/

/**
 * @param  array<string, string>  $values
 */
function notificationsRender(string $template, array $values, Channel $channel, string $field): string
{
    return Renderer::render(TemplateSyntax::parse($template), $values, $channel, $field);
}

// ---- e-mail body: HTML-escaped (AC-41) --------------------------------------

it('escapes a value in an e-mail body so markup never arrives as markup', function () {
    expect(notificationsRender('<p>Hi {{name}}</p>', ['name' => '<script>alert(1)</script>'], Channel::Email, 'body'))
        ->toBe('<p>Hi &lt;script&gt;alert(1)&lt;/script&gt;</p>');
});

it('escapes every one of the five characters, once', function () {
    expect(notificationsRender('{{v}}', ['v' => '& < > " \''], Channel::Email, 'body'))
        ->toBe('&amp; &lt; &gt; &quot; &#039;');
});

it('escapes an ampersand in a value exactly once: an entity is not left alone and not double-processed', function () {
    expect(notificationsRender('{{v}}', ['v' => '&amp;'], Channel::Email, 'body'))->toBe('&amp;amp;')
        ->and(notificationsRender('{{a}}{{b}}', ['a' => '&', 'b' => 'amp;'], Channel::Email, 'body'))->toBe('&amp;amp;');
});

it('leaves multi-byte characters as they are when escaping', function () {
    expect(notificationsRender('{{v}}', ['v' => 'Zoë 你好'], Channel::Email, 'body'))->toBe('Zoë 你好');
});

it('lets a URL value through the same escape as any other value in an e-mail body (AC-43)', function () {
    expect(notificationsRender('<a href="{{u}}">x</a>', ['u' => 'https://example.com/?a=1&b=2'], Channel::Email, 'body'))
        ->toBe('<a href="https://example.com/?a=1&amp;b=2">x</a>');
});

// ---- everything else: plain text (AC-42) ------------------------------------

it('does not escape an e-mail subject: an ampersand stays an ampersand', function () {
    expect(notificationsRender('Tom {{v}} Jerry', ['v' => '&'], Channel::Email, 'subject'))->toBe('Tom & Jerry');
});

it('cleans a value in every plain-text field', function (Channel $channel, string $field) {
    expect(notificationsRender('[{{v}}]', ['v' => "a\r\nBcc: x@y\t\u{202E}"], $channel, $field))->toBe('[aBcc: x@y ]');
})->with([
    'e-mail subject' => [Channel::Email, 'subject'],
    'sms body' => [Channel::Sms, 'body'],
    'whatsapp body' => [Channel::Whatsapp, 'body'],
    'push body' => [Channel::Push, 'body'],
    'in-app title' => [Channel::InApp, 'subject'],
    'in-app body' => [Channel::InApp, 'body'],
]);

it('keeps an ampersand and angle brackets in a plain-text body', function () {
    expect(notificationsRender('{{v}}', ['v' => 'a & <b>'], Channel::Sms, 'body'))->toBe('a & <b>');
});

// ---- the template's own text (AC-45) ----------------------------------------

it('emits the template author\'s own markup unchanged', function () {
    expect(notificationsRender('<b>Hi</b> & welcome {{name}}', ['name' => 'Ada'], Channel::Email, 'body'))
        ->toBe('<b>Hi</b> & welcome Ada');
});

it('does not clean the template author\'s own text in a plain-text field', function () {
    expect(notificationsRender("Line one\nLine two {{n}}", ['n' => '1'], Channel::Sms, 'body'))->toBe("Line one\nLine two 1");
});

// ---- single pass (AC-44) ----------------------------------------------------

it('inserts a value that looks like a placeholder literally and never evaluates it', function (Channel $channel) {
    expect(notificationsRender('{{a}} / {{b}}', ['a' => '{{b}}', 'b' => 'SECOND'], $channel, 'body'))->toBe('{{b}} / SECOND');
})->with([[Channel::Email], [Channel::Sms]]);

it('never lets one value reach another variable', function () {
    expect(notificationsRender('{{a}}', ['a' => '{{secret}}', 'secret' => 'LEAK'], Channel::Email, 'body'))->toBe('{{secret}}');
});

// ---- determinism (AC-46) ----------------------------------------------------

it('renders the same input to byte-identical output every time', function () {
    $tokens = TemplateSyntax::parse('<p>{{name}} owes {{total}}</p>');
    $values = ['name' => 'Ada & Co', 'total' => '12.50'];

    $first = Renderer::render($tokens, $values, Channel::Email, 'body');

    for ($i = 0; $i < 5; $i++) {
        expect(Renderer::render($tokens, $values, Channel::Email, 'body'))->toBe($first);
    }
});

// ---- absent optional values -------------------------------------------------

it('renders an absent optional variable as nothing', function () {
    expect(notificationsRender('Due: {{due}}.', [], Channel::Sms, 'body'))->toBe('Due: .');
});

// ---- length (AC-48) ---------------------------------------------------------

it('refuses a rendered sms or whatsapp body over 1,600 characters, never truncating', function (Channel $channel) {
    $template = '{{v}}';

    expect(notificationsRender($template, ['v' => str_repeat('a', 1600)], $channel, 'body'))->toBe(str_repeat('a', 1600));

    try {
        notificationsRender($template, ['v' => str_repeat('a', 1601)], $channel, 'body');
    } catch (NotificationRefused $refused) {
        expect($refused->reason)->toBe(NotificationRefusal::RenderedTooLong)
            ->and($refused->field)->toBe('body')
            ->and($refused->context)->toBe(['length' => 1601, 'limit' => 1600]);

        return;
    }

    throw new RuntimeException('The over-long body was accepted.');
})->with([[Channel::Sms], [Channel::Whatsapp]]);

it('measures the rendered length after escaping, since that is what is sent', function () {
    $refused = null;

    try {
        notificationsRender('{{v}}', ['v' => str_repeat('&', 4001)], Channel::Email, 'body');
    } catch (NotificationRefused $caught) {
        $refused = $caught;
    }

    expect($refused?->reason)->toBe(NotificationRefusal::RenderedTooLong);
});

it('caps a rendered body at 20,000 and a rendered subject at 255 on the other channels', function () {
    expect(strlen(notificationsRender('{{v}}', ['v' => str_repeat('a', 20000)], Channel::Push, 'body')))->toBe(20000)
        ->and(fn () => notificationsRender('{{v}}', ['v' => str_repeat('a', 20001)], Channel::Push, 'body'))->toThrow(NotificationRefused::class)
        ->and(strlen(notificationsRender('{{v}}', ['v' => str_repeat('a', 255)], Channel::Email, 'subject')))->toBe(255)
        ->and(fn () => notificationsRender('{{v}}', ['v' => str_repeat('a', 256)], Channel::Email, 'subject'))->toThrow(NotificationRefused::class);
});

it('counts a multi-byte rendered body in characters', function () {
    expect(mb_strlen(notificationsRender('{{v}}', ['v' => str_repeat('é', 1600)], Channel::Sms, 'body')))->toBe(1600);
});

it('refuses a field that is neither subject nor body', function () {
    expect(fn () => Renderer::render([], [], Channel::Email, 'preheader'))->toThrow(InvalidArgumentException::class);
});
