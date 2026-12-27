using System.Text;
using System.Text.Encodings.Web;
using System.Text.Json;
using FlexiPOS.PrintAgent.Http;

namespace FlexiPOS.PrintAgent.Rendering;

/// <summary>
/// Turns the <c>content</c> of a job into a model, or into path-tagged errors (AC-39). Everything the renderer
/// needs to be sure of is checked here, so a document that passes always renders and a bad one is caught at
/// submission, never as a later <c>failed</c> job. Also writes the canonical form: the parsed model with every default
/// filled in, in a fixed order, which is what idempotency compares and what is stored.
/// </summary>
internal static class ContentParser
{
    public const int MaxFeedLines = 20;

    private static readonly string[] Aligns = ["left", "center", "right"];
    private static readonly string[] CutModes = ["partial", "full"];
    private static readonly string[] BlockTypes = ["text", "row", "rule", "feed", "cut", "drawer"];
    private static readonly string[] Formats = [JobContent.DocumentFormat, JobContent.RawFormat];

    /// <summary>Parses the <c>content</c> member of a job body. Returns null, with errors recorded, if it is not valid.</summary>
    public static JobContent? Parse(JsonElement content, string path, List<ValidationError> errors)
    {
        var before = errors.Count;
        var fields = FieldReader.ForObject(content, path, errors);

        if (fields is null)
        {
            return null;
        }

        var format = fields.ReadChoice("format", required: true, Formats);
        JobContent? result = null;

        switch (format)
        {
            case JobContent.RawFormat:
                result = ParseRaw(fields, errors);
                break;
            case JobContent.DocumentFormat:
                result = ParseDocument(fields, errors);
                break;
        }

        if (format is not null)
        {
            // With no valid format the other fields cannot be judged; do not report them all as unknown as well.
            fields.RejectUnknown();
        }

        return errors.Count > before ? null : result;
    }

    /// <summary>Rebuilds the model from what <see cref="Canonical"/> stored. Throws if the stored bytes are not valid.</summary>
    public static JobContent FromStored(string format, byte[] stored)
    {
        if (format == JobContent.RawFormat)
        {
            return new RawContent(stored);
        }

        using var document = JsonDocument.Parse(stored);
        var errors = new List<ValidationError>();
        var content = Parse(document.RootElement, "content", errors);

        return content ?? throw new InvalidOperationException("The stored document is no longer valid.");
    }

    /// <summary>The bytes stored for a job: the decoded bytes for raw content, canonical JSON for a document.</summary>
    public static byte[] Canonical(JobContent content)
    {
        if (content is RawContent raw)
        {
            return raw.Data;
        }

        using var stream = new MemoryStream();
        using (var writer = new Utf8JsonWriter(stream, new JsonWriterOptions { Encoder = JavaScriptEncoder.Default }))
        {
            writer.WriteStartObject();
            writer.WriteString("format", JobContent.DocumentFormat);
            writer.WriteStartArray("blocks");

            foreach (var block in ((DocumentContent)content).Document.Blocks)
            {
                WriteBlock(writer, block);
            }

            writer.WriteEndArray();
            writer.WriteEndObject();
        }

        return stream.ToArray();
    }

    private static JobContent? ParseRaw(FieldReader fields, List<ValidationError> errors)
    {
        var path = fields.PathOf("data_base64");
        var encoded = fields.ReadString("data_base64", required: true, maxLength: int.MaxValue);

        if (encoded is null)
        {
            return null;
        }

        if (!TryDecodeStrictBase64(encoded, out var bytes))
        {
            errors.Add(ValidationError.Invalid(path, "Must be standard base64 (RFC 4648 section 4) with padding."));

            return null;
        }

        return new RawContent(bytes);
    }

    private static bool TryDecodeStrictBase64(string text, out byte[] bytes)
    {
        bytes = [];

        // Convert.TryFromBase64String skips whitespace; the contract says standard base64 and nothing else.
        if (text.Length % 4 != 0 || !text.All(c => char.IsAsciiLetterOrDigit(c) || c is '+' or '/' or '='))
        {
            return false;
        }

        var buffer = new byte[text.Length / 4 * 3];

        if (!Convert.TryFromBase64String(text, buffer, out var written) || written == 0)
        {
            return false;
        }

        bytes = buffer[..written];

        return true;
    }

    private static JobContent? ParseDocument(FieldReader fields, List<ValidationError> errors)
    {
        var path = fields.PathOf("blocks");

        if (fields.Raw("blocks") is not { } blocks)
        {
            errors.Add(ValidationError.Required(path));

            return null;
        }

        if (blocks.ValueKind != JsonValueKind.Array)
        {
            errors.Add(ValidationError.Invalid(path, "Must be a list of blocks."));

            return null;
        }

        if (blocks.GetArrayLength() == 0)
        {
            errors.Add(ValidationError.Required(path));

            return null;
        }

        var parsed = new List<Block>();
        var index = 0;

        foreach (var element in blocks.EnumerateArray())
        {
            if (ParseBlock(element, $"{path}[{index}]", errors) is { } block)
            {
                parsed.Add(block);
            }

            index++;
        }

        return new DocumentContent(new PrintDocument(parsed));
    }

    private static Block? ParseBlock(JsonElement element, string path, List<ValidationError> errors)
    {
        var fields = FieldReader.ForObject(element, path, errors);

        if (fields is null)
        {
            return null;
        }

        var type = fields.ReadChoice("type", required: true, BlockTypes);

        if (type is null)
        {
            // Without a known type the allowed fields are unknown too; do not pile unknown_field on top.
            return null;
        }

        Block? block = null;

        switch (type)
        {
            case "text":
            {
                var text = fields.ReadString("text", required: true, maxLength: int.MaxValue);
                var align = fields.ReadChoice("align", required: false, Aligns) ?? "left";
                var bold = fields.ReadBool("bold", required: false) ?? false;
                block = text is null ? null : new TextBlock(text, ToAlign(align), bold);
                break;
            }

            case "row":
            {
                var left = fields.ReadString("left", required: false, maxLength: int.MaxValue, minLength: 0) ?? string.Empty;
                var right = fields.ReadString("right", required: false, maxLength: int.MaxValue, minLength: 0) ?? string.Empty;
                var bold = fields.ReadBool("bold", required: false) ?? false;

                if (left.Length == 0 && right.Length == 0)
                {
                    errors.Add(ValidationError.Required(fields.PathOf("left")));
                }

                block = new RowBlock(left, right, bold);
                break;
            }

            case "rule":
            {
                var character = ReadRuleCharacter(fields, errors);
                block = new RuleBlock(character ?? "-");
                break;
            }

            case "feed":
            {
                var lines = fields.ReadInt("lines", required: true, min: 0, max: MaxFeedLines);
                block = lines is null ? null : new FeedBlock(lines.Value);
                break;
            }

            case "cut":
            {
                var mode = fields.ReadChoice("mode", required: false, CutModes) ?? "partial";
                block = new CutBlock(mode == "full" ? CutMode.Full : CutMode.Partial);
                break;
            }

            case "drawer":
                block = new DrawerBlock();
                break;
        }

        fields.RejectUnknown();

        return block;
    }

    private static string? ReadRuleCharacter(FieldReader fields, List<ValidationError> errors)
    {
        var text = fields.ReadString("char", required: false, maxLength: int.MaxValue);

        if (text is null)
        {
            return null;
        }

        if (text.EnumerateRunes().Count() != 1)
        {
            errors.Add(ValidationError.Invalid(fields.PathOf("char"), "Must be exactly one character."));

            return null;
        }

        return text;
    }

    private static TextAlign ToAlign(string align) => align switch
    {
        "center" => TextAlign.Center,
        "right" => TextAlign.Right,
        _ => TextAlign.Left,
    };

    private static void WriteBlock(Utf8JsonWriter writer, Block block)
    {
        writer.WriteStartObject();

        switch (block)
        {
            case TextBlock text:
                writer.WriteString("type", "text");
                writer.WriteString("text", text.Text);
                writer.WriteString("align", text.Align.ToString().ToLowerInvariant());
                writer.WriteBoolean("bold", text.Bold);
                break;
            case RowBlock row:
                writer.WriteString("type", "row");
                writer.WriteString("left", row.Left);
                writer.WriteString("right", row.Right);
                writer.WriteBoolean("bold", row.Bold);
                break;
            case RuleBlock rule:
                writer.WriteString("type", "rule");
                writer.WriteString("char", rule.Character);
                break;
            case FeedBlock feed:
                writer.WriteString("type", "feed");
                writer.WriteNumber("lines", feed.Lines);
                break;
            case CutBlock cut:
                writer.WriteString("type", "cut");
                writer.WriteString("mode", cut.Mode.ToString().ToLowerInvariant());
                break;
            case DrawerBlock:
                writer.WriteString("type", "drawer");
                break;
            default:
                throw new InvalidOperationException($"Unknown block {block.GetType().Name}.");
        }

        writer.WriteEndObject();
    }
}
