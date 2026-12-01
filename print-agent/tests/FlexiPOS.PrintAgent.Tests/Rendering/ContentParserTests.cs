using System.Text;
using System.Text.Json;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Rendering;

namespace FlexiPOS.PrintAgent.Tests.Rendering;

/// <summary>AC-38 and AC-39: what a job's content may be, and the exact path of what it may not.</summary>
public class ContentParserTests
{
    private static (JobContent? Content, List<ValidationError> Errors) Parse(string json)
    {
        using var document = JsonDocument.Parse(json);
        var errors = new List<ValidationError>();
        var content = ContentParser.Parse(document.RootElement, "content", errors);

        return (content, errors);
    }

    private static string Blocks(params string[] blocks) =>
        $$"""{"format":"document","blocks":[{{string.Join(',', blocks)}}]}""";

    private static List<(string Path, string Code)> Problems(string json)
    {
        var (content, errors) = Parse(json);
        Assert.Null(content);

        return errors.Select(error => (error.Path, error.Code)).ToList();
    }

    // Valid documents

    [Fact]
    public void Every_block_type_parses_with_its_defaults_filled_in()
    {
        var (content, errors) = Parse(Blocks(
            """{"type":"text","text":"a"}""",
            """{"type":"row","left":"l","right":"r"}""",
            """{"type":"rule"}""",
            """{"type":"feed","lines":0}""",
            """{"type":"cut"}""",
            """{"type":"drawer"}"""));

        Assert.Empty(errors);
        var blocks = ((DocumentContent)content!).Document.Blocks;
        Assert.Equal(
            new Block[]
            {
                new TextBlock("a", TextAlign.Left, false),
                new RowBlock("l", "r", false),
                new RuleBlock("-"),
                new FeedBlock(0),
                new CutBlock(CutMode.Partial),
                new DrawerBlock(),
            },
            blocks);
    }

    [Fact]
    public void Explicit_values_are_kept()
    {
        var (content, errors) = Parse(Blocks(
            """{"type":"text","text":"a","align":"right","bold":true}""",
            """{"type":"row","left":"","right":"r","bold":true}""",
            """{"type":"rule","char":"="}""",
            """{"type":"feed","lines":20}""",
            """{"type":"cut","mode":"full"}"""));

        Assert.Empty(errors);
        Assert.Equal(
            new Block[]
            {
                new TextBlock("a", TextAlign.Right, true),
                new RowBlock("", "r", true),
                new RuleBlock("="),
                new FeedBlock(20),
                new CutBlock(CutMode.Full),
            },
            ((DocumentContent)content!).Document.Blocks);
    }

    [Fact]
    public void A_document_of_only_a_drawer_block_is_valid()
    {
        var (content, errors) = Parse(Blocks("""{"type":"drawer"}"""));

        Assert.Empty(errors);
        Assert.IsType<DrawerBlock>(Assert.Single(((DocumentContent)content!).Document.Blocks));
    }

    [Fact]
    public void A_rule_character_outside_the_basic_plane_is_one_character()
    {
        var (content, errors) = Parse(Blocks("""{"type":"rule","char":"😀"}"""));

        Assert.Empty(errors);
        Assert.Equal("😀", ((RuleBlock)Assert.Single(((DocumentContent)content!).Document.Blocks)).Character);
    }

    // AC-39: bad documents

    [Fact]
    public void An_empty_block_list_is_required_at_content_blocks()
    {
        Assert.Equal([("content.blocks", "required")], Problems("""{"format":"document","blocks":[]}"""));
    }

    [Fact]
    public void A_missing_block_list_is_required_and_a_non_list_is_invalid()
    {
        Assert.Equal([("content.blocks", "required")], Problems("""{"format":"document"}"""));
        Assert.Equal([("content.blocks", "invalid")], Problems("""{"format":"document","blocks":{}}"""));
        Assert.Equal([("content.blocks", "required")], Problems("""{"format":"document","blocks":null}"""));
    }

    [Fact]
    public void An_unknown_block_type_points_at_the_blocks_type_and_does_not_also_flag_its_fields()
    {
        var problems = Problems(Blocks("""{"type":"drawer"}""", """{"type":"barcode","data":"123"}"""));

        Assert.Equal([("content.blocks[1].type", "invalid")], problems);
    }

    [Fact]
    public void A_block_with_no_type_is_required_at_its_type()
    {
        Assert.Equal([("content.blocks[0].type", "required")], Problems(Blocks("""{"text":"a"}""")));
    }

    [Fact]
    public void A_block_that_is_not_an_object_is_invalid_at_its_index()
    {
        Assert.Equal([("content.blocks[2]", "invalid")], Problems(Blocks("""{"type":"drawer"}""", """{"type":"drawer"}""", "\"text\"")));
    }

    [Fact]
    public void A_text_block_with_no_text_or_empty_text_is_required_at_its_text()
    {
        Assert.Equal([("content.blocks[0].text", "required")], Problems(Blocks("""{"type":"text"}""")));
        Assert.Equal([("content.blocks[0].text", "required")], Problems(Blocks("""{"type":"text","text":""}""")));
        Assert.Equal([("content.blocks[0].text", "required")], Problems(Blocks("""{"type":"text","text":null}""")));
        Assert.Equal([("content.blocks[0].text", "invalid")], Problems(Blocks("""{"type":"text","text":5}""")));
    }

    [Theory]
    [InlineData("""{"type":"text","text":"a","align":"centre"}""")]
    [InlineData("""{"type":"text","text":"a","align":"middle"}""")]
    [InlineData("""{"type":"text","text":"a","align":"Left"}""")]
    [InlineData("""{"type":"text","text":"a","align":1}""")]
    public void An_unknown_alignment_is_invalid_at_its_align(string block)
    {
        Assert.Equal([("content.blocks[0].align", "invalid")], Problems(Blocks(block)));
    }

    [Theory]
    [InlineData(-1, "out_of_range")]
    [InlineData(21, "out_of_range")]
    [InlineData(1000, "out_of_range")]
    public void A_feed_outside_0_to_20_is_out_of_range_at_its_lines(int lines, string code)
    {
        Assert.Equal([("content.blocks[1].lines", code)], Problems(Blocks("""{"type":"drawer"}""", $$"""{"type":"feed","lines":{{lines}}}""")));
    }

    [Fact]
    public void A_feed_without_lines_or_with_a_non_integer_is_rejected_at_its_lines()
    {
        Assert.Equal([("content.blocks[0].lines", "required")], Problems(Blocks("""{"type":"feed"}""")));
        Assert.Equal([("content.blocks[0].lines", "invalid")], Problems(Blocks("""{"type":"feed","lines":1.5}""")));
        Assert.Equal([("content.blocks[0].lines", "invalid")], Problems(Blocks("""{"type":"feed","lines":"3"}""")));
    }

    [Theory]
    [InlineData("""{"type":"rule","char":""}""", "required")]
    [InlineData("""{"type":"rule","char":"ab"}""", "invalid")]
    [InlineData("""{"type":"rule","char":"--"}""", "invalid")]
    [InlineData("""{"type":"rule","char":5}""", "invalid")]
    public void A_rule_char_that_is_not_exactly_one_character_is_rejected_at_its_char(string block, string code)
    {
        Assert.Equal([("content.blocks[0].char", code)], Problems(Blocks(block)));
    }

    [Theory]
    [InlineData("""{"type":"cut","mode":"half"}""")]
    [InlineData("""{"type":"cut","mode":"FULL"}""")]
    public void An_unknown_cut_mode_is_invalid_at_its_mode(string block)
    {
        Assert.Equal([("content.blocks[0].mode", "invalid")], Problems(Blocks(block)));
    }

    [Theory]
    [InlineData("""{"type":"row"}""")]
    [InlineData("""{"type":"row","left":"","right":""}""")]
    [InlineData("""{"type":"row","left":null,"right":null}""")]
    public void A_row_with_both_parts_empty_is_rejected_at_its_left(string block)
    {
        Assert.Equal([("content.blocks[0].left", "required")], Problems(Blocks(block)));
    }

    [Fact]
    public void A_row_part_of_the_wrong_type_is_invalid()
    {
        Assert.Equal([("content.blocks[0].right", "invalid")], Problems(Blocks("""{"type":"row","left":"a","right":5}""")));
    }

    [Theory]
    [InlineData("""{"type":"text","text":"a","colour":"red"}""", "content.blocks[0].colour")]
    [InlineData("""{"type":"text","text":"a","lines":3}""", "content.blocks[0].lines")]
    [InlineData("""{"type":"drawer","pin":2}""", "content.blocks[0].pin")]
    [InlineData("""{"type":"feed","lines":1,"text":"x"}""", "content.blocks[0].text")]
    [InlineData("""{"type":"cut","char":"-"}""", "content.blocks[0].char")]
    [InlineData("""{"type":"rule","bold":true}""", "content.blocks[0].bold")]
    [InlineData("""{"type":"row","left":"a","align":"right"}""", "content.blocks[0].align")]
    public void A_field_the_block_type_does_not_define_is_an_unknown_field_at_its_path(string block, string path)
    {
        Assert.Equal([(path, "unknown_field")], Problems(Blocks(block)));
    }

    [Fact]
    public void Problems_in_several_blocks_are_all_reported_with_their_own_index()
    {
        var problems = Problems(Blocks(
            """{"type":"text","text":""}""",
            """{"type":"feed","lines":99}""",
            """{"type":"text","text":"ok"}""",
            """{"type":"cut","mode":"x"}"""));

        Assert.Equal(
            [("content.blocks[0].text", "required"), ("content.blocks[1].lines", "out_of_range"), ("content.blocks[3].mode", "invalid")],
            problems);
    }

    [Fact]
    public void The_path_prefix_follows_where_the_content_sits_in_the_request()
    {
        using var document = JsonDocument.Parse("""{"format":"document","blocks":[{"type":"nope"}]}""");
        var errors = new List<ValidationError>();

        ContentParser.Parse(document.RootElement, "elsewhere", errors);

        Assert.Equal("elsewhere.blocks[0].type", Assert.Single(errors).Path);
    }

    // The content object itself

    [Theory]
    [InlineData("[]")]
    [InlineData("\"document\"")]
    [InlineData("5")]
    public void Content_that_is_not_an_object_is_invalid_at_content(string json)
    {
        Assert.Equal([("content", "invalid")], Problems(json));
    }

    [Fact]
    public void A_missing_or_unknown_format_is_rejected_at_the_format()
    {
        Assert.Equal([("content.format", "required")], Problems("""{"blocks":[{"type":"drawer"}]}"""));
        Assert.Equal([("content.format", "invalid")], Problems("""{"format":"pdf","blocks":[]}"""));
        Assert.Equal([("content.format", "invalid")], Problems("""{"format":"Document","blocks":[]}"""));
    }

    [Fact]
    public void Fields_of_the_other_format_are_unknown()
    {
        Assert.Equal([("content.data_base64", "unknown_field")], Problems("""{"format":"document","blocks":[{"type":"drawer"}],"data_base64":"AAAA"}"""));
        Assert.Equal([("content.blocks", "unknown_field")], Problems("""{"format":"raw","data_base64":"AAAA","blocks":[]}"""));
    }

    // AC-38: raw

    [Fact]
    public void Raw_content_decodes_to_exactly_the_given_bytes()
    {
        byte[] bytes = [0x1B, 0x40, 0x00, 0xFF, 0x80, 0x0A];
        var (content, errors) = Parse($$"""{"format":"raw","data_base64":"{{Convert.ToBase64String(bytes)}}"}""");

        Assert.Empty(errors);
        Assert.Equal(bytes, ((RawContent)content!).Data);
    }

    [Theory]
    [InlineData("AA==", 1)]
    [InlineData("AAA=", 2)]
    [InlineData("AAAA", 3)]
    public void Padding_is_honoured(string encoded, int length)
    {
        var (content, errors) = Parse($$"""{"format":"raw","data_base64":"{{encoded}}"}""");

        Assert.Empty(errors);
        Assert.Equal(length, ((RawContent)content!).Data.Length);
    }

    [Theory]
    [InlineData("")]
    [InlineData("====")]
    [InlineData("AA")]                 // no padding
    [InlineData("AAA")]
    [InlineData("A")]
    [InlineData("AA=A")]
    [InlineData("AA A")]               // whitespace inside
    [InlineData("AAAA\n")]
    [InlineData(" AAAA")]
    [InlineData("AA-_")]               // base64url, not standard base64
    [InlineData("AAA*")]
    [InlineData("é===")]
    public void Raw_data_that_is_empty_or_not_standard_base64_is_rejected_at_data_base64(string encoded)
    {
        var json = JsonSerializer.Serialize(new { format = "raw", data_base64 = encoded });

        var problems = Problems(json);

        var problem = Assert.Single(problems);
        Assert.Equal("content.data_base64", problem.Path);
        Assert.Contains(problem.Code, new[] { "invalid", "required" });
    }

    [Fact]
    public void Raw_content_without_data_is_required_and_with_a_number_is_invalid()
    {
        Assert.Equal([("content.data_base64", "required")], Problems("""{"format":"raw"}"""));
        Assert.Equal([("content.data_base64", "invalid")], Problems("""{"format":"raw","data_base64":12}"""));
    }

    // Canonical form

    [Fact]
    public void Canonical_form_ignores_whitespace_key_order_and_whether_a_default_was_written_out()
    {
        var terse = Parse(Blocks("""{"type":"text","text":"é"}""", """{"type":"cut"}""")).Content!;
        var verbose = Parse("""
            { "blocks": [
                { "bold": false, "align": "left", "text": "é", "type": "text" },
                { "mode": "partial", "type": "cut" }
              ],
              "format": "document" }
            """).Content!;

        Assert.Equal(ContentParser.Canonical(terse), ContentParser.Canonical(verbose));
    }

    [Fact]
    public void Canonical_form_differs_when_anything_that_matters_differs()
    {
        var baseline = ContentParser.Canonical(Parse(Blocks("""{"type":"text","text":"a"}""")).Content!);

        foreach (var other in new[]
        {
            Blocks("""{"type":"text","text":"b"}"""),
            Blocks("""{"type":"text","text":"a","bold":true}"""),
            Blocks("""{"type":"text","text":"a","align":"center"}"""),
            Blocks("""{"type":"text","text":"a"}""", """{"type":"cut"}"""),
        })
        {
            Assert.NotEqual(baseline, ContentParser.Canonical(Parse(other).Content!));
        }
    }

    [Fact]
    public void Canonical_form_is_ascii_and_stable_so_it_can_be_hashed()
    {
        var content = Parse(Blocks("""{"type":"text","text":"Café සිංහල 😀 \"q\" \u0001"}""")).Content!;

        var first = ContentParser.Canonical(content);
        var second = ContentParser.Canonical(content);

        Assert.Equal(first, second);
        Assert.All(first, b => Assert.True(b < 0x80));
    }

    [Fact]
    public void A_stored_document_parses_back_to_the_same_model()
    {
        var original = Parse(Blocks(
            """{"type":"text","text":"Café\n𝄞","align":"right","bold":true}""",
            """{"type":"row","left":"a","right":"b"}""",
            """{"type":"rule","char":"😀"}""",
            """{"type":"feed","lines":4}""",
            """{"type":"cut","mode":"full"}""",
            """{"type":"drawer"}""")).Content!;

        var back = ContentParser.FromStored("document", ContentParser.Canonical(original));

        Assert.Equal(((DocumentContent)original).Document.Blocks, ((DocumentContent)back).Document.Blocks);
    }

    [Fact]
    public void Stored_raw_bytes_come_back_as_they_were()
    {
        byte[] bytes = [1, 2, 3, 0xFF];

        Assert.Equal(bytes, ((RawContent)ContentParser.FromStored("raw", bytes)).Data);
        Assert.Equal(bytes, ContentParser.Canonical(new RawContent(bytes)));
    }

    [Fact]
    public void A_stored_document_that_is_no_longer_valid_is_an_error_not_a_silent_empty_print()
    {
        Assert.Throws<InvalidOperationException>(() => ContentParser.FromStored("document", Encoding.UTF8.GetBytes("""{"format":"document","blocks":[]}""")));
    }
}
