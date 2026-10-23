namespace FlexiPOS.PrintAgent.Rendering;

/// <summary>
/// Turns a validated document into ESC/POS bytes (contract section 6.3), a pure function of the document and the
/// printer's characters per line. Text goes through <see cref="PrinterText"/>, so no document text can become a
/// printer command; the only control bytes in the output are the ones this class writes.
/// </summary>
internal static class EscPosRenderer
{
    private const byte Esc = 0x1B;
    private const byte Gs = 0x1D;
    private const byte Lf = 0x0A;

    /// <summary>One copy of a document: initialise, select PC858, then every block in order.</summary>
    public static byte[] Render(PrintDocument document, int charsPerLine)
    {
        var output = new List<byte>(256);

        output.AddRange([Esc, 0x40]);          // ESC @      initialise
        output.AddRange([Esc, 0x74, 0x13]);    // ESC t 19   select code page PC858

        foreach (var block in document.Blocks)
        {
            RenderBlock(output, block, charsPerLine);
        }

        return [.. output];
    }

    /// <summary>
    /// What is sent for a job: the rendered document (or the raw bytes) repeated <paramref name="copies"/> times, so
    /// the job is one write. Raw bytes are repeated exactly; nothing is added between or around them.
    /// </summary>
    public static byte[] RenderJob(JobContent content, int charsPerLine, int copies)
    {
        var one = content switch
        {
            DocumentContent document => Render(document.Document, charsPerLine),
            RawContent raw => raw.Data,
            _ => throw new InvalidOperationException($"Unknown content {content.GetType().Name}."),
        };

        var all = new byte[one.Length * copies];

        for (var i = 0; i < copies; i++)
        {
            one.CopyTo(all, i * one.Length);
        }

        return all;
    }

    private static void RenderBlock(List<byte> output, Block block, int width)
    {
        switch (block)
        {
            case TextBlock text:
                Select(output, text.Align, text.Bold);
                Lines(output, PrinterText.Sanitise(text.Text).SelectMany(line => TextLayout.Wrap(line, width)));
                break;

            case RowBlock row:
                Select(output, TextAlign.Left, row.Bold);
                Lines(output, TextLayout.Row(PrinterText.SanitiseSingleLine(row.Left), PrinterText.SanitiseSingleLine(row.Right), width));
                break;

            case RuleBlock rule:
                Select(output, TextAlign.Left, bold: false);
                // A carriage return is removed by sanitising, which would leave nothing to repeat: print ? then.
                var sanitised = PrinterText.SanitiseSingleLine(rule.Character);
                Lines(output, [new string(sanitised.Length > 0 ? sanitised[0] : PrinterText.Replacement, width)]);
                break;

            case FeedBlock feed:
                output.AddRange(Enumerable.Repeat(Lf, feed.Lines));
                break;

            case CutBlock cut:
                // GS V 66 0 feeds to the cut position and cuts partially; GS V 65 0 cuts fully.
                output.AddRange([Gs, 0x56, cut.Mode == CutMode.Full ? (byte)0x41 : (byte)0x42, 0x00]);
                break;

            case DrawerBlock:
                output.AddRange([Esc, 0x70, 0x00, 0x19, 0xFA]);   // ESC p 0 25 250: pulse pin 2
                break;

            default:
                throw new InvalidOperationException($"Unknown block {block.GetType().Name}.");
        }
    }

    private static void Select(List<byte> output, TextAlign align, bool bold)
    {
        output.AddRange([Esc, 0x61, (byte)align]);           // ESC a n   0 left, 1 center, 2 right
        output.AddRange([Esc, 0x45, bold ? (byte)1 : (byte)0]);   // ESC E b
    }

    private static void Lines(List<byte> output, IEnumerable<string> lines)
    {
        foreach (var line in lines)
        {
            output.AddRange(PrinterText.Encode(line));
            output.Add(Lf);
        }
    }
}
