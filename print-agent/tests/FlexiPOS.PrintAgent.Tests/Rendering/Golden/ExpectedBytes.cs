namespace FlexiPOS.PrintAgent.Tests.Rendering.Golden;

/// <summary>
/// The golden receipt written out by hand from the contract's byte table (section 6.3), with the line layout worked
/// out on paper: no call into the renderer, the encoder or the layout code. A golden file regenerated from the renderer
/// would prove nothing; this is what it is compared against as well.
/// </summary>
internal static class ExpectedBytes
{
    private const byte Esc = 0x1B;
    private const byte Gs = 0x1D;
    private const byte Lf = 0x0A;
    private const byte EAcute = 0x82;    // CP858: e with acute
    private const byte Euro = 0xD5;      // CP858: euro sign

    public static byte[] Receipt(int width)
    {
        var b = new List<byte>();

        void Select(byte align, byte bold) => b.AddRange([Esc, (byte)'a', align, Esc, (byte)'E', bold]);
        void Line(params object[] parts)
        {
            foreach (var part in parts)
            {
                switch (part)
                {
                    case string text:
                        b.AddRange(System.Text.Encoding.ASCII.GetBytes(text));
                        break;
                    case byte one:
                        b.Add(one);
                        break;
                }
            }

            b.Add(Lf);
        }

        b.AddRange([Esc, (byte)'@']);
        b.AddRange([Esc, (byte)'t', 0x13]);

        Select(1, 1);
        Line("FLEXIPOS DEMO");

        Select(1, 0);
        if (width == 42)
        {
            Line("Caf", EAcute, " Colombo, 123 Galle Road, Colombo 03");
        }
        else
        {
            Line("Caf", EAcute, " Colombo, 123 Galle Road,");
            Line("Colombo 03");
        }

        Select(0, 0);
        Line("Receipt #1042");

        Select(2, 0);
        Line("Total: ", Euro, "1,550.00");

        // row "Tea x2" / "300.00": 6 + 6 characters, the rest is padding up to the last column
        Select(0, 0);
        Line("Tea x2", new string(' ', width - 12), "300.00");

        // row "Chicken fried rice with extra spring onions" / "1,250.00"
        Select(0, 0);
        if (width == 42)
        {
            // left wraps at 42 - 8 - 1 = 33: "Chicken fried rice with extra" is 29 characters, then 5 spaces, then 8
            Line("Chicken fried rice with extra", "     ", "1,250.00");
            Line("spring onions");
        }
        else
        {
            // left wraps at 32 - 8 - 1 = 23: "Chicken fried rice with" is 23 characters, then 1 space, then 8
            Line("Chicken fried rice with", " ", "1,250.00");
            Line("extra spring onions");
        }

        Select(0, 0);
        Line(new string('=', width));

        b.AddRange([Lf, Lf, Lf]);
        b.AddRange([Gs, (byte)'V', 0x42, 0x00]);

        return [.. b];
    }

    /// <summary>The document the bytes above were written for, as a client would send it.</summary>
    public const string DocumentJson = """
        {
          "format": "document",
          "blocks": [
            { "type": "text", "text": "FLEXIPOS DEMO", "align": "center", "bold": true },
            { "type": "text", "text": "Café Colombo, 123 Galle Road, Colombo 03", "align": "center" },
            { "type": "text", "text": "Receipt #1042" },
            { "type": "text", "text": "Total: €1,550.00", "align": "right" },
            { "type": "row", "left": "Tea x2", "right": "300.00" },
            { "type": "row", "left": "Chicken fried rice with extra spring onions", "right": "1,250.00" },
            { "type": "rule", "char": "=" },
            { "type": "feed", "lines": 3 },
            { "type": "cut", "mode": "partial" }
          ]
        }
        """;
}
