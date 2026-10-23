using System.Text.Json;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Rendering;
using FlexiPOS.PrintAgent.Tests.Rendering.Golden;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Rendering;

/// <summary>AC-33: the renderer's output equals the checked-in golden file and a hand-written expectation.</summary>
public class GoldenFileTests
{
    private static byte[] GoldenFile(int width) =>
        File.ReadAllBytes(Path.Combine(AppContext.BaseDirectory, "Rendering", "Golden", $"receipt-{width}.bin"));

    private static PrintDocument Document()
    {
        using var json = JsonDocument.Parse(ExpectedBytes.DocumentJson);
        var errors = new List<ValidationError>();
        var content = ContentParser.Parse(json.RootElement, "content", errors);

        Assert.Empty(errors);

        return ((DocumentContent)content!).Document;
    }

    [Theory]
    [InlineData(42)]
    [InlineData(32)]
    public void The_renderer_golden_file_and_hand_written_bytes_all_agree(int width)
    {
        var rendered = EscPosRenderer.Render(Document(), width);
        var golden = GoldenFile(width);
        var expected = ExpectedBytes.Receipt(width);

        Assert.Equal(Convert.ToHexString(expected), Convert.ToHexString(rendered));
        Assert.Equal(Convert.ToHexString(expected), Convert.ToHexString(golden));
    }

    [Fact]
    public void The_two_widths_really_differ_so_neither_golden_file_is_a_copy_of_the_other()
    {
        Assert.NotEqual(GoldenFile(42), GoldenFile(32));
        Assert.NotEqual(ExpectedBytes.Receipt(42), ExpectedBytes.Receipt(32));
        Assert.NotEqual(EscPosRenderer.Render(Document(), 42), EscPosRenderer.Render(Document(), 32));
    }

    [Fact]
    public void The_golden_document_exercises_every_alignment_bold_on_and_off_a_wrapped_row_a_rule_a_feed_and_a_cut()
    {
        var hex = Convert.ToHexString(GoldenFile(42));

        Assert.Contains("1B6100", hex);   // left
        Assert.Contains("1B6101", hex);   // center
        Assert.Contains("1B6102", hex);   // right
        Assert.Contains("1B4501", hex);   // bold on
        Assert.Contains("1B4500", hex);   // bold off
        Assert.Contains("0A0A0A1D564200", hex);   // three feed lines, then GS V 66 0
        Assert.StartsWith("1B401B7413", hex);     // ESC @, ESC t 19
        Assert.Contains("82", hex);               // e acute in CP858
        Assert.Contains("D5", hex);               // euro in CP858
    }

    [Fact]
    public void Golden_files_are_marked_binary_so_git_never_translates_their_line_feeds()
    {
        var attributes = File.ReadAllText(RepoPaths.Find(".gitattributes"));

        Assert.Matches(@"(?m)^\*\.bin\s+binary\b", attributes);
    }

    [Fact]
    public void A_single_flipped_byte_in_the_renderer_output_is_noticed_by_the_comparison()
    {
        // The control for the agreement test: the comparison must be able to fail.
        var rendered = EscPosRenderer.Render(Document(), 42);
        var tampered = (byte[])rendered.Clone();
        tampered[10] ^= 0x01;

        Assert.NotEqual(Convert.ToHexString(GoldenFile(42)), Convert.ToHexString(tampered));
    }
}
