namespace FlexiPOS.PrintAgent.Rendering;

public enum TextAlign
{
    Left,
    Center,
    Right,
}

public enum CutMode
{
    Partial,
    Full,
}

/// <summary>One block of a structured document (contract section 6.2). Parsed and validated, so rendering cannot fail.</summary>
internal abstract record Block;

internal sealed record TextBlock(string Text, TextAlign Align, bool Bold) : Block;

internal sealed record RowBlock(string Left, string Right, bool Bold) : Block;

/// <summary>The rule character is a single Unicode scalar, kept as a string because it may be outside the BMP.</summary>
internal sealed record RuleBlock(string Character) : Block;

internal sealed record FeedBlock(int Lines) : Block;

internal sealed record CutBlock(CutMode Mode) : Block;

internal sealed record DrawerBlock : Block;

internal sealed record PrintDocument(IReadOnlyList<Block> Blocks);

/// <summary>What a job prints: a structured document the agent renders, or bytes it sends unchanged.</summary>
internal abstract record JobContent
{
    public const string DocumentFormat = "document";
    public const string RawFormat = "raw";

    public abstract string Format { get; }
}

internal sealed record DocumentContent(PrintDocument Document) : JobContent
{
    public override string Format => DocumentFormat;
}

internal sealed record RawContent(byte[] Data) : JobContent
{
    public override string Format => RawFormat;
}
