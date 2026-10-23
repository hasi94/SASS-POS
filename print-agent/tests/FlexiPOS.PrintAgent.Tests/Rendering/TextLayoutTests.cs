using System.Text;
using FlexiPOS.PrintAgent.Rendering;

namespace FlexiPOS.PrintAgent.Tests.Rendering;

/// <summary>AC-34: wrapping and rows, with the width as a hard limit.</summary>
public class TextLayoutTests
{
    // Wrap

    [Fact]
    public void A_line_that_fits_is_left_exactly_as_it_is()
    {
        Assert.Equal(["  two  spaces  "], TextLayout.Wrap("  two  spaces  ", 20));
        Assert.Equal([""], TextLayout.Wrap("", 20));
        Assert.Equal([new string('x', 20)], TextLayout.Wrap(new string('x', 20), 20));
    }

    [Fact]
    public void A_long_line_breaks_at_word_boundaries()
    {
        var lines = TextLayout.Wrap("the quick brown fox jumps over the lazy dog", 20);

        Assert.Equal(["the quick brown fox", "jumps over the lazy", "dog"], lines);
    }

    [Fact]
    public void A_word_that_does_not_fit_on_the_current_line_starts_the_next()
    {
        Assert.Equal(["aaaa bbbb", "cccc"], TextLayout.Wrap("aaaa bbbb cccc", 9));
        Assert.Equal(["aaaa bbbb", "cccc"], TextLayout.Wrap("aaaa bbbb cccc", 10));
        Assert.Equal(["aaaa bbbb cccc"], TextLayout.Wrap("aaaa bbbb cccc", 14));
    }

    [Fact]
    public void A_word_longer_than_the_line_is_cut_at_the_width()
    {
        Assert.Equal(["abcde", "fghij", "klm"], TextLayout.Wrap("abcdefghijklm", 5));
        Assert.Equal(["abcde", "fghij"], TextLayout.Wrap("abcdefghij", 5));
    }

    [Fact]
    public void A_long_word_among_short_ones_is_cut_and_the_remainder_continues_the_line()
    {
        Assert.Equal(["ab", "abcde", "fghij", "klm x", "y"], TextLayout.Wrap("ab abcdefghijklm x y", 5).Take(5));
    }

    [Fact]
    public void Runs_of_spaces_collapse_where_a_line_is_broken()
    {
        Assert.Equal(["a b c", "d e"], TextLayout.Wrap("a    b    c    d    e", 5));
    }

    [Fact]
    public void A_line_of_only_spaces_longer_than_the_width_becomes_one_empty_line()
    {
        Assert.Equal([""], TextLayout.Wrap(new string(' ', 30), 20));
    }

    // Row

    [Fact]
    public void A_row_that_fits_ends_its_right_part_exactly_at_the_last_column()
    {
        var lines = TextLayout.Row("Tea x2", "300.00", 42);

        var line = Assert.Single(lines);
        Assert.Equal(42, line.Length);
        Assert.StartsWith("Tea x2", line);
        Assert.EndsWith("300.00", line);
        Assert.Equal(new string(' ', 30), line[6..36]);
    }

    [Fact]
    public void A_row_that_only_just_fits_with_one_space_between_has_exactly_one_space()
    {
        var line = Assert.Single(TextLayout.Row(new string('a', 10), new string('b', 9), 20));

        Assert.Equal(new string('a', 10) + " " + new string('b', 9), line);
    }

    [Fact]
    public void A_row_one_character_too_wide_wraps_instead()
    {
        var lines = TextLayout.Row(new string('a', 10), new string('b', 10), 20);

        // 10 + 1 + 10 = 21 > 20: left wraps at 20 - 10 - 1 = 9
        Assert.Equal(2, lines.Count);
        Assert.All(lines, line => Assert.True(line.Length <= 20));
    }

    [Fact]
    public void A_row_whose_parts_do_not_fit_wraps_the_left_part_and_keeps_the_right_part_on_the_first_line()
    {
        var lines = TextLayout.Row("Chicken fried rice with extra spring onions", "1,250.00", 42);

        Assert.Equal(["Chicken fried rice with extra     1,250.00", "spring onions"], lines);
        Assert.Equal(42, lines[0].Length);
    }

    [Fact]
    public void When_the_right_part_alone_is_too_long_the_left_part_prints_first_then_the_right_part_right_aligned()
    {
        var right = "A very long price description that cannot share a line";
        var lines = TextLayout.Row("Item", right, 30);

        Assert.Equal("Item", lines[0]);
        Assert.All(lines.Skip(1), line =>
        {
            Assert.Equal(30, line.Length);
            Assert.True(line.TrimStart().Length > 0);
        });
        Assert.Equal(right.Split(' ').OrderBy(w => w), string.Join(' ', lines.Skip(1).Select(l => l.Trim())).Split(' ').OrderBy(w => w));
    }

    [Fact]
    public void The_right_part_only_counts_as_too_long_when_it_exceeds_width_minus_two()
    {
        // right = width - 2 still shares the first line; right = width - 1 does not.
        var shares = TextLayout.Row("abc def", new string('9', 18), 20);
        var apart = TextLayout.Row("abc def", new string('9', 19), 20);

        // left wraps at 20 - 18 - 1 = 1, so it is cut a character at a time: a b c d e f
        Assert.Equal(6, shares.Count);
        Assert.StartsWith("a ", shares[0]);
        Assert.Equal(20, shares[0].Length);
        Assert.EndsWith(new string('9', 18), shares[0]);
        Assert.Equal("abc def", apart[0]);
        Assert.Equal(new string(' ', 1) + new string('9', 19), apart[1]);
    }

    [Fact]
    public void A_row_with_no_right_part_is_just_wrapped_text_and_with_no_left_part_is_right_aligned()
    {
        Assert.Equal(["abc"], TextLayout.Row("abc", "", 20));
        Assert.Equal([new string(' ', 14) + "300.00"], TextLayout.Row("", "300.00", 20));
        Assert.Equal(["one two", "three"], TextLayout.Row("one two three", "", 8));
    }

    // Property: nothing is ever longer than the width

    [Fact]
    public void No_wrapped_or_row_line_is_ever_longer_than_the_width_whatever_the_text()
    {
        var random = new Random(42);
        var words = new[] { "a", "bb", "ccc", "dddd", "eeeee", "x", "1,250.00", "Supercalifragilisticexpialidocious", new string('z', 90), "" };

        for (var i = 0; i < 3000; i++)
        {
            var width = random.Next(20, 81);
            string Phrase()
            {
                var builder = new StringBuilder();
                var count = random.Next(0, 25);

                for (var w = 0; w < count; w++)
                {
                    builder.Append(words[random.Next(words.Length)]).Append(random.Next(4) == 0 ? "   " : " ");
                }

                return builder.ToString().TrimEnd();
            }

            var left = Phrase();
            var right = Phrase();

            foreach (var line in TextLayout.Wrap(left, width))
            {
                Assert.True(line.Length <= width, $"wrap width {width}: '{line}'");
            }

            foreach (var line in TextLayout.Row(left, right, width))
            {
                Assert.True(line.Length <= width, $"row width {width}: '{line}' from '{left}' | '{right}'");
            }
        }
    }

    [Fact]
    public void Wrapping_never_loses_or_reorders_a_character_other_than_spaces()
    {
        var random = new Random(7);

        for (var i = 0; i < 1000; i++)
        {
            var width = random.Next(20, 60);
            var text = string.Join(' ', Enumerable.Range(0, random.Next(1, 30)).Select(_ => new string('k', random.Next(1, 70))));

            var rebuilt = string.Concat(TextLayout.Wrap(text, width));

            Assert.Equal(text.Replace(" ", string.Empty), rebuilt.Replace(" ", string.Empty));
        }
    }
}
