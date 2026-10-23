using System.Text;
using FlexiPOS.PrintAgent.Rendering;

namespace FlexiPOS.PrintAgent.Tests.Rendering;

/// <summary>AC-35: code page 858, `?` for what it cannot hold, no control characters through.</summary>
public class PrinterTextTests
{
    private static string One(string text) => Assert.Single(PrinterText.Sanitise(text));

    [Fact]
    public void Plain_ascii_passes_through_unchanged()
    {
        const string Text = "Hello, World! 0123456789 ~`!@#$%^&*()_+-=[]{}|;:'\",.<>/?\\";

        Assert.Equal(Text, One(Text));
    }

    [Theory]
    [InlineData("Café", new byte[] { 0x43, 0x61, 0x66, 0x82 })]
    [InlineData("€", new byte[] { 0xD5 })]
    [InlineData("ñ Ñ ü Ü", new byte[] { 0xA4, 0x20, 0xA5, 0x20, 0x81, 0x20, 0x9A })]
    [InlineData("£", new byte[] { 0x9C })]
    public void Latin_letters_and_the_euro_sign_encode_to_their_cp858_bytes(string text, byte[] expected)
    {
        Assert.Equal(expected, PrinterText.Encode(One(text)));
    }

    [Theory]
    [InlineData("සිංහල")]          // Sinhala
    [InlineData("தமிழ்")]          // Tamil
    [InlineData("日本語")]
    [InlineData("Привет")]
    public void Scripts_the_code_page_does_not_have_become_one_question_mark_per_character(string text)
    {
        var sanitised = One(text);

        Assert.Equal(text.EnumerateRunes().Count(), sanitised.Length);
        Assert.All(sanitised, c => Assert.Equal('?', c));
    }

    [Fact]
    public void An_emoji_is_one_question_mark_not_two()
    {
        Assert.Equal("a?b", One("a😀b"));
        Assert.Equal("??", One("😀👍"));
    }

    [Fact]
    public void A_lone_surrogate_is_one_question_mark_and_does_not_throw()
    {
        Assert.Equal("a?b", One("a\ud83db"));
    }

    [Fact]
    public void A_decomposed_accent_is_composed_into_the_character_the_code_page_has()
    {
        Assert.Equal(new byte[] { 0x82 }, PrinterText.Encode(One("é")));
    }

    [Fact]
    public void The_default_best_fit_is_not_used_so_a_macron_does_not_turn_into_a_plain_letter()
    {
        // Encoding.GetEncoding(858) with no fallback turns a-macron into a (plan M7). The agent must print ?.
        Assert.Equal("?", One("ā"));
        Assert.Equal("?", One("ł"));
    }

    [Fact]
    public void The_encoder_itself_replaces_what_the_code_page_lacks_rather_than_best_fitting_it()
    {
        // Encode is only ever given sanitised text, so this is the second line of defence: the explicit fallback.
        Assert.Equal(new byte[] { 0x3F }, PrinterText.Encode("ā"));
        Assert.Equal(new byte[] { 0x3F }, PrinterText.Encode("ł"));
        Assert.Equal(new byte[] { 0x3F, 0x3F }, PrinterText.Encode("😀"));
    }

    [Fact]
    public void A_tab_becomes_a_space_and_a_carriage_return_is_removed()
    {
        Assert.Equal("a b", One("a\tb"));
        Assert.Equal("ab", One("a\rb"));
    }

    [Fact]
    public void A_line_feed_ends_a_line()
    {
        Assert.Equal(["one", "two", "", "four"], PrinterText.Sanitise("one\ntwo\n\nfour"));
        Assert.Equal(["one", "two"], PrinterText.Sanitise("one\r\ntwo"));
    }

    [Fact]
    public void A_line_feed_in_single_line_text_becomes_a_space()
    {
        Assert.Equal("a b", PrinterText.SanitiseSingleLine("a\nb"));
    }

    [Fact]
    public void Every_control_character_except_tab_return_and_line_feed_becomes_a_question_mark_so_no_command_can_get_through()
    {
        for (var code = 0; code < 0xA0; code++)
        {
            if (code is '\t' or '\r' or '\n')
            {
                continue;
            }

            var c = (char)code;

            if (!char.IsControl(c))
            {
                continue;
            }

            Assert.Equal("?", One(c.ToString()));
        }
    }

    [Fact]
    public void The_escape_and_gs_bytes_of_a_drawer_kick_in_text_print_as_question_marks()
    {
        var sanitised = One("before\u001bp\0\u0019úafter\u001dVA\0");
        var bytes = PrinterText.Encode(sanitised);

        Assert.DoesNotContain((byte)0x1B, bytes);
        Assert.DoesNotContain((byte)0x1D, bytes);
        Assert.DoesNotContain((byte)0x00, bytes);
        Assert.All(bytes, b => Assert.True(b >= 0x20 && b != 0x7F, $"control byte 0x{b:X2} survived"));
    }

    [Fact]
    public void Every_output_byte_of_arbitrary_text_is_printable_whatever_the_input()
    {
        var random = new Random(20261022);
        var alphabet = "abcXYZ 019 \t\r\n\0\u001b\u007f\u0085é€ñකக😀\ud800​́.,-";

        for (var i = 0; i < 2000; i++)
        {
            var text = new string(Enumerable.Range(0, random.Next(0, 60)).Select(_ => alphabet[random.Next(alphabet.Length)]).ToArray());

            foreach (var line in PrinterText.Sanitise(text))
            {
                var bytes = PrinterText.Encode(line);

                Assert.Equal(line.Length, bytes.Length);   // one byte, one column
                Assert.All(bytes, b => Assert.True(b >= 0x20 && b != 0x7F));
            }
        }
    }

    [Fact]
    public void Rendering_text_with_every_unicode_scalar_class_never_throws()
    {
        var everything = new StringBuilder();

        for (var code = 0; code < 0x3000; code++)
        {
            if (code is >= 0xD800 and <= 0xDFFF)
            {
                continue;
            }

            everything.Append(char.ConvertFromUtf32(code));
        }

        everything.Append("😀\ud800");
        var lines = PrinterText.Sanitise(everything.ToString());

        Assert.All(lines, line => PrinterText.Encode(line));
    }
}
