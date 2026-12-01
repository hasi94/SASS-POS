using FlexiPOS.PrintAgent.Rendering;

namespace FlexiPOS.PrintAgent.Tests.Rendering;

/// <summary>AC-33 to AC-38: the bytes each block emits, copies, raw, and that text cannot become commands.</summary>
public class EscPosRendererTests
{
    private static readonly byte[] Header = [0x1B, 0x40, 0x1B, 0x74, 0x13];

    private static byte[] Doc(params Block[] blocks) => EscPosRenderer.Render(new PrintDocument(blocks), 42);

    private static byte[] Header_(params byte[][] rest) => [.. Header, .. rest.SelectMany(part => part)];

    [Fact]
    public void Every_copy_starts_with_initialise_and_select_code_page_858()
    {
        Assert.Equal(Header, Doc(new FeedBlock(0)));
        Assert.Equal(Header, Doc());
    }

    [Theory]
    [InlineData(TextAlign.Left, 0, false, 0)]
    [InlineData(TextAlign.Center, 1, false, 0)]
    [InlineData(TextAlign.Right, 2, true, 1)]
    public void A_text_block_sets_alignment_and_bold_then_ends_each_line_with_a_line_feed(TextAlign align, byte n, bool bold, byte b)
    {
        var bytes = Doc(new TextBlock("Hi", align, bold));

        Assert.Equal(Header_([0x1B, 0x61, n], [0x1B, 0x45, b], [0x48, 0x69, 0x0A]), bytes);
    }

    [Fact]
    public void A_text_block_with_a_line_feed_inside_is_two_lines()
    {
        var bytes = Doc(new TextBlock("a\nb", TextAlign.Left, false));

        Assert.Equal(Header_([0x1B, 0x61, 0], [0x1B, 0x45, 0], [0x61, 0x0A], [0x62, 0x0A]), bytes);
    }

    [Fact]
    public void A_text_block_that_wraps_prints_each_wrapped_line()
    {
        var narrow = EscPosRenderer.Render(new PrintDocument([new TextBlock("aaaa bbbb cccc", TextAlign.Left, false)]), 9);
        var wide = EscPosRenderer.Render(new PrintDocument([new TextBlock("aaaa bbbb cccc", TextAlign.Left, false)]), 20);

        Assert.Equal(Header_([0x1B, 0x61, 0], [0x1B, 0x45, 0], "aaaa bbbb\ncccc\n"u8.ToArray()), narrow);
        Assert.Equal(Header_([0x1B, 0x61, 0], [0x1B, 0x45, 0], "aaaa bbbb cccc\n"u8.ToArray()), wide);
    }

    [Fact]
    public void A_row_block_is_left_aligned_with_the_rows_bold_and_one_padded_line()
    {
        var bytes = EscPosRenderer.Render(new PrintDocument([new RowBlock("Tea", "300", Bold: true)]), 20);

        Assert.Equal(Header_([0x1B, 0x61, 0], [0x1B, 0x45, 1], System.Text.Encoding.ASCII.GetBytes("Tea" + new string(' ', 14) + "300\n")), bytes);
    }

    [Fact]
    public void A_rule_block_is_left_aligned_not_bold_and_the_character_repeated_to_the_width()
    {
        var bytes = EscPosRenderer.Render(new PrintDocument([new RuleBlock("=")]), 32);

        Assert.Equal(Header_([0x1B, 0x61, 0], [0x1B, 0x45, 0], System.Text.Encoding.ASCII.GetBytes(new string('=', 32) + "\n")), bytes);
    }

    [Fact]
    public void A_rule_of_a_character_the_code_page_lacks_is_a_row_of_question_marks()
    {
        var bytes = EscPosRenderer.Render(new PrintDocument([new RuleBlock("─")]), 20);   // U+2500 is in CP858, so it prints as 0xC4

        Assert.Equal(Header_([0x1B, 0x61, 0], [0x1B, 0x45, 0], [.. Enumerable.Repeat((byte)0xC4, 20), 0x0A]), bytes);

        var unmappable = EscPosRenderer.Render(new PrintDocument([new RuleBlock("😀")]), 20);

        Assert.Equal(Header_([0x1B, 0x61, 0], [0x1B, 0x45, 0], [.. Enumerable.Repeat((byte)'?', 20), 0x0A]), unmappable);
    }

    [Theory]
    [InlineData("\r")]
    [InlineData("\u001b")]
    [InlineData("\n")]
    public void A_rule_of_a_control_character_never_emits_it(string character)
    {
        var bytes = EscPosRenderer.Render(new PrintDocument([new RuleBlock(character)]), 20);
        var line = bytes[(Header.Length + 6)..];

        Assert.Equal(21, line.Length);
        Assert.DoesNotContain((byte)0x1B, line);
    }

    [Theory]
    [InlineData(0)]
    [InlineData(1)]
    [InlineData(20)]
    public void A_feed_block_is_that_many_line_feeds_and_nothing_else(int lines)
    {
        Assert.Equal(Header_(Enumerable.Repeat((byte)0x0A, lines).ToArray()), Doc(new FeedBlock(lines)));
    }

    [Theory]
    [InlineData(CutMode.Partial, 0x42)]
    [InlineData(CutMode.Full, 0x41)]
    public void A_cut_block_is_gs_v_with_the_mode_and_feeds_to_the_cut_position(CutMode mode, byte m)
    {
        Assert.Equal(Header_([0x1D, 0x56, m, 0x00]), Doc(new CutBlock(mode)));
    }

    [Fact]
    public void A_drawer_block_is_the_pin_2_pulse_at_its_position()
    {
        var bytes = Doc(new TextBlock("a", TextAlign.Left, false), new DrawerBlock(), new FeedBlock(1));

        Assert.Equal(
            Header_([0x1B, 0x61, 0], [0x1B, 0x45, 0], [0x61, 0x0A], [0x1B, 0x70, 0x00, 0x19, 0xFA], [0x0A]),
            bytes);
    }

    [Fact]
    public void A_document_of_only_a_drawer_block_is_valid_and_is_just_the_pulse()
    {
        Assert.Equal(Header_([0x1B, 0x70, 0x00, 0x19, 0xFA]), Doc(new DrawerBlock()));
    }

    [Fact]
    public void A_document_is_not_cut_unless_it_has_a_cut_block()
    {
        var bytes = Doc(new TextBlock("a", TextAlign.Left, false), new FeedBlock(5), new RuleBlock("-"));

        Assert.False(ContainsSequence(bytes, [0x1D, 0x56]));
    }

    [Fact]
    public void Text_cannot_inject_printer_commands()
    {
        // ESC p 0 25 250 (drawer), GS V 66 0 (cut), ESC @ (reset), written into a product name.
        var hostile = "Tea\u001bp\0\u0019ú\u001dVB\0\u001b@";
        var bytes = Doc(new TextBlock(hostile, TextAlign.Left, false), new RowBlock(hostile, hostile, false));

        Assert.False(ContainsSequence(bytes, [0x1B, 0x70]), "drawer pulse injected");
        Assert.False(ContainsSequence(bytes, [0x1D, 0x56]), "cut injected");
        Assert.Equal(1, CountSequence(bytes, [0x1B, 0x40]));   // only the renderer's own initialise
    }

    [Fact]
    public void The_only_escape_bytes_in_a_rendered_text_document_are_the_ones_the_renderer_writes()
    {
        var bytes = Doc(new TextBlock("\u001bX\u001dY", TextAlign.Left, false));

        // Header (ESC @, ESC t) + block prefix (ESC a, ESC E): 4 escapes. Nothing from the text.
        Assert.Equal(4, bytes.Count(b => b == 0x1B));
        Assert.Empty(bytes.Where(b => b == 0x1D));
    }

    [Fact]
    public void Characters_outside_the_code_page_print_as_question_marks_and_never_throw()
    {
        var bytes = Doc(new TextBlock("සිංහල தமிழ் 😀", TextAlign.Left, false));
        var text = bytes[(Header.Length + 6)..];

        Assert.Equal(System.Text.Encoding.ASCII.GetBytes("????? ????? ?\n"), text);
    }

    // copies and raw (AC-37, AC-38)

    [Fact]
    public void Copies_repeat_the_whole_rendered_document_each_with_its_own_header_and_cut()
    {
        var content = new DocumentContent(new PrintDocument([new TextBlock("a", TextAlign.Left, false), new CutBlock(CutMode.Partial)]));
        var one = EscPosRenderer.RenderJob(content, 42, 1);

        var three = EscPosRenderer.RenderJob(content, 42, 3);

        Assert.Equal([.. one, .. one, .. one], three);
        Assert.Equal(3, CountSequence(three, [0x1B, 0x40]));
        Assert.Equal(3, CountSequence(three, [0x1D, 0x56, 0x42, 0x00]));
        Assert.Equal(one, EscPosRenderer.Render(content.Document, 42));
    }

    [Theory]
    [InlineData(1)]
    [InlineData(2)]
    [InlineData(10)]
    public void Raw_bytes_are_sent_exactly_as_given_repeated_with_nothing_added(int copies)
    {
        byte[] raw = [0x1B, 0x40, 0x00, 0xFF, 0x0A, 0x1D, 0x56, 0x00];

        var bytes = EscPosRenderer.RenderJob(new RawContent(raw), 42, copies);

        Assert.Equal(raw.Length * copies, bytes.Length);

        for (var i = 0; i < copies; i++)
        {
            Assert.Equal(raw, bytes[(i * raw.Length)..((i + 1) * raw.Length)]);
        }
    }

    [Fact]
    public void Raw_content_gets_no_initialise_no_code_page_and_no_cut()
    {
        var bytes = EscPosRenderer.RenderJob(new RawContent([0x41]), 42, 1);

        Assert.Equal([0x41], bytes);
    }

    [Fact]
    public void The_characters_per_line_is_the_printers_not_the_documents()
    {
        var document = new PrintDocument([new RowBlock("Tea", "300", false)]);

        var wide = EscPosRenderer.Render(document, 42);
        var narrow = EscPosRenderer.Render(document, 32);

        Assert.Equal(wide.Length - 10, narrow.Length);
    }

    [Fact]
    public void No_printed_line_is_ever_longer_than_the_width_for_generated_text_at_every_width()
    {
        var random = new Random(20261022);
        var alphabet = "abc defg hijklm nopq  rstuvwxyz 0123456789 \n\t\r€é\u0d9a😀\u001b.,";

        string Text() => new(Enumerable.Range(0, random.Next(1, 200)).Select(_ => alphabet[random.Next(alphabet.Length)]).ToArray());

        string Short(string text) => text[..Math.Min(text.Length, 1 + random.Next(30))];

        for (var i = 0; i < 1500; i++)
        {
            var width = random.Next(20, 81);
            var text = Text();
            var block = (i % 3) switch
            {
                0 => (Block)new TextBlock(text, (TextAlign)random.Next(3), random.Next(2) == 0),
                1 => new RowBlock(Text(), random.Next(3) == 0 ? string.Empty : Short(Text()), false),
                _ => new RuleBlock(alphabet[random.Next(alphabet.Length)].ToString()),
            };

            if (block is RowBlock { Left: "", Right: "" })
            {
                continue;
            }

            var bytes = EscPosRenderer.Render(new PrintDocument([block]), width);
            var body = bytes[(Header.Length + 6)..];   // after ESC @ ESC t 19 and the block's ESC a n ESC E b

            Assert.Equal(0x0A, body[^1]);

            foreach (var line in System.Text.Encoding.Latin1.GetString(body[..^1]).Split('\n'))
            {
                Assert.True(line.Length <= width, $"width {width}: a printed line has {line.Length} characters");
            }

            Assert.DoesNotContain((byte)0x1B, body);
        }
    }

    private static bool ContainsSequence(byte[] haystack, byte[] needle) => CountSequence(haystack, needle) > 0;

    private static int CountSequence(byte[] haystack, byte[] needle)
    {
        var count = 0;

        for (var i = 0; i + needle.Length <= haystack.Length; i++)
        {
            if (haystack.AsSpan(i, needle.Length).SequenceEqual(needle))
            {
                count++;
            }
        }

        return count;
    }
}
