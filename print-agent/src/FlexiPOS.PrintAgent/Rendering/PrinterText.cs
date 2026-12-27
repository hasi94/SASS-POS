using System.Text;

namespace FlexiPOS.PrintAgent.Rendering;

/// <summary>
/// Text for the printer: code page 858 (Latin-1 with the euro sign), never throwing, never letting document text
/// become printer commands (D-13, D-25, D-26).
///
/// MEASURED (plan M6, M7): the code page needs <c>CodePagesEncodingProvider</c> registered; and without an explicit
/// replacement fallback <c>Encoding.GetEncoding(858)</c> uses best-fit, which silently turns a-macron into a. The
/// fallback is therefore always explicit. <see cref="Sanitise"/> removes everything the code page cannot hold before
/// encoding, so the fallback is a second line of defence, and an emoji becomes one <c>?</c> rather than the two a
/// raw UTF-16 encoder would give.
/// </summary>
internal static class PrinterText
{
    public const int CodePage = 858;
    public const char Replacement = '?';

    private static readonly Encoding Cp858;
    private static readonly HashSet<int> Encodable;

    static PrinterText()
    {
        Encoding.RegisterProvider(CodePagesEncodingProvider.Instance);
        Cp858 = Encoding.GetEncoding(CodePage, new EncoderReplacementFallback("?"), new DecoderReplacementFallback("?"));

        // Every printable character the code page holds, found by decoding each printable byte. Bytes below 0x20 and
        // 0x7F are control codes, not characters.
        Encodable = [];

        for (var b = 0x20; b <= 0xFF; b++)
        {
            if (b == 0x7F)
            {
                continue;
            }

            var decoded = Cp858.GetString([(byte)b]);

            // An undefined byte decodes to the replacement '?'; only the real '?' (0x3F) counts as that character.
            if (decoded.Length == 1 && (decoded[0] != Replacement || b == Replacement))
            {
                Encodable.Add(decoded[0]);
            }
        }
    }

    /// <summary>
    /// Splits <paramref name="text"/> into lines of printable characters. <c>\n</c> ends a line; <c>\r</c> is
    /// dropped; a tab becomes a space; every other control character and every character CP858 cannot encode becomes
    /// one <c>?</c> (one per Unicode scalar, so an emoji is one). With <paramref name="newlineAsSpace"/> a line break
    /// becomes a space instead and there is always exactly one line (used for the parts of a row).
    /// </summary>
    public static IReadOnlyList<string> Sanitise(string text, bool newlineAsSpace = false)
    {
        text = ComposeAccents(text);
        var lines = new List<string>();
        var current = new StringBuilder();

        foreach (var rune in text.EnumerateRunes())
        {
            if (rune.Value == '\n')
            {
                if (newlineAsSpace)
                {
                    current.Append(' ');
                }
                else
                {
                    lines.Add(current.ToString());
                    current.Clear();
                }
            }
            else if (rune.Value == '\r')
            {
                continue;
            }
            else if (rune.Value == '\t')
            {
                current.Append(' ');
            }
            else if (rune.IsBmp && Encodable.Contains(rune.Value))
            {
                current.Append((char)rune.Value);
            }
            else
            {
                current.Append(Replacement);
            }
        }

        lines.Add(current.ToString());

        return lines;
    }

    /// <summary>Sanitises text that must stay on one line (the rule character, the parts of a row).</summary>
    public static string SanitiseSingleLine(string text) => Sanitise(text, newlineAsSpace: true)[0];

    /// <summary>
    /// CP858 bytes of already sanitised text. One byte per character, so the length in bytes is the width in columns.
    /// </summary>
    public static byte[] Encode(string sanitised) => Cp858.GetBytes(sanitised);

    private static string ComposeAccents(string text)
    {
        try
        {
            // "e" + combining acute becomes the single character é that the code page has.
            return text.Normalize(NormalizationForm.FormC);
        }
        catch (ArgumentException)
        {
            // A lone surrogate cannot be normalised; EnumerateRunes turns it into U+FFFD, which prints as ?.
            return text;
        }
    }
}
