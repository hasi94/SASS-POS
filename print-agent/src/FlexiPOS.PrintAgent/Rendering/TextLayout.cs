using System.Text;

namespace FlexiPOS.PrintAgent.Rendering;

/// <summary>
/// Wrapping and the two-column row (contract section 6.2). Works on sanitised text, where one character is one
/// printer column. No line it returns is longer than the width it was given.
/// </summary>
internal static class TextLayout
{
    /// <summary>
    /// A line that fits is returned as it is. A longer one is broken at spaces; a word longer than the width is cut
    /// at the width. Runs of spaces collapse to one where a line is broken. An empty line stays an empty line.
    /// </summary>
    public static IReadOnlyList<string> Wrap(string line, int width)
    {
        if (line.Length <= width)
        {
            return [line];
        }

        var lines = new List<string>();
        var current = new StringBuilder();

        foreach (var word in line.Split(' ', StringSplitOptions.RemoveEmptyEntries))
        {
            var remaining = word;

            if (remaining.Length > width)
            {
                if (current.Length > 0)
                {
                    lines.Add(current.ToString());
                    current.Clear();
                }

                while (remaining.Length > width)
                {
                    lines.Add(remaining[..width]);
                    remaining = remaining[width..];
                }
            }

            if (current.Length == 0)
            {
                current.Append(remaining);
            }
            else if (current.Length + 1 + remaining.Length <= width)
            {
                current.Append(' ').Append(remaining);
            }
            else
            {
                lines.Add(current.ToString());
                current.Clear().Append(remaining);
            }
        }

        if (current.Length > 0 || lines.Count == 0)
        {
            lines.Add(current.ToString());
        }

        return lines;
    }

    /// <summary>
    /// A row of item and price. If both fit with a space between, the right part ends exactly at the last column.
    /// Otherwise the left part wraps at <c>width - len(right) - 1</c> and the right part stays on the first line. If the
    /// right part alone is longer than <c>width - 2</c>, the left part is printed wrapped to the full width and then the
    /// right part, wrapped, each of its lines ending at the last column.
    /// </summary>
    public static IReadOnlyList<string> Row(string left, string right, int width)
    {
        if (right.Length == 0)
        {
            return Wrap(left, width);
        }

        if (left.Length == 0)
        {
            return RightAligned(right, width);
        }

        if (left.Length + 1 + right.Length <= width)
        {
            return [left + new string(' ', width - left.Length - right.Length) + right];
        }

        if (right.Length > width - 2)
        {
            return [.. Wrap(left, width), .. RightAligned(right, width)];
        }

        var wrapped = Wrap(left, width - right.Length - 1);
        var result = new List<string>(wrapped)
        {
            [0] = wrapped[0] + new string(' ', width - wrapped[0].Length - right.Length) + right,
        };

        return result;
    }

    private static IReadOnlyList<string> RightAligned(string text, int width) =>
        [.. Wrap(text, width).Select(line => new string(' ', width - line.Length) + line)];
}
