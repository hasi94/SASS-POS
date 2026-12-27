using System.Text;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Pairing;

public sealed class PairingServiceTests : IDisposable
{
    private readonly TempDirectory _temp = new();
    private readonly FakeTimeProvider _time = new(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
    private readonly PairingStore _store;
    private readonly PairingCodeIssuer _issuer;
    private readonly PairingService _service;

    public PairingServiceTests()
    {
        var options = new PrintAgentOptions();
        var database = new AgentDatabase(DataDirectory.Prepare(Path.Combine(_temp.FullPath, "agent")));
        database.EnsureSchema();
        _store = new PairingStore(database);
        _issuer = new PairingCodeIssuer(_store, _time, options);
        _service = new PairingService(_store, _time, options);
    }

    public void Dispose() => _temp.Dispose();

    private static string Wrong(string code) => code == "00000000" ? "00000001" : "00000000";

    [Fact]
    public void A_code_is_eight_digits_and_displayed_with_a_hyphen()
    {
        var issued = _issuer.Issue();

        Assert.Matches(@"^\d{8}$", issued.Digits);
        Assert.Matches(@"^\d{4}-\d{4}$", issued.Display);
        Assert.Equal(issued.Digits, issued.Display.Replace("-", string.Empty));
        Assert.Equal(TimeSpan.FromMinutes(10), issued.Lifetime);
        Assert.Equal(_time.GetUtcNow() + TimeSpan.FromMinutes(10), issued.ExpiresAt);
    }

    [Fact]
    public void Codes_are_random_and_keep_leading_zeros()
    {
        var codes = Enumerable.Range(0, 40).Select(_ => Secrets.NewCode()).ToList();

        Assert.All(codes, code => Assert.Equal(8, code.Length));
        Assert.True(codes.Distinct().Count() > 35, "forty random 8-digit codes should hardly ever collide");
        Assert.Equal("00000007", 7.ToString("D8"));
    }

    [Theory]
    [InlineData("12345678", "12345678")]
    [InlineData("1234-5678", "12345678")]
    [InlineData("0000-0001", "00000001")]
    [InlineData("1234567", null)]
    [InlineData("123456789", null)]
    [InlineData("1234--5678", null)]
    [InlineData("123-45678", null)]
    [InlineData("1234 5678", null)]
    [InlineData(" 12345678", null)]
    [InlineData("1234567a", null)]
    [InlineData("１２３４５６７８", null)]   // full-width digits are not ASCII digits
    [InlineData("", null)]
    [InlineData(null, null)]
    public void Codes_are_accepted_with_or_without_one_hyphen_after_the_fourth_digit(string? submitted, string? expected)
    {
        Assert.Equal(expected, Secrets.NormalizeCode(submitted));
    }

    [Fact]
    public async Task A_valid_code_pairs_and_returns_a_43_character_token()
    {
        var code = _issuer.Issue().Digits;

        var outcome = await _service.PairAsync(code, "Till 1");

        Assert.True(outcome.Succeeded);
        Assert.Matches(@"^[A-Za-z0-9_-]{43}$", outcome.Token);
        Assert.Equal(_time.GetUtcNow(), outcome.PairedAt);
        Assert.True(_service.IsPaired());
        Assert.Equal("Till 1", _store.Read().ClientName);
        Assert.Equal(TokenCheck.Valid, _service.ValidateToken("Bearer " + outcome.Token));
    }

    [Fact]
    public async Task A_code_works_once()
    {
        var code = _issuer.Issue().Digits;
        await _service.PairAsync(code, null);

        var second = await _service.PairAsync(code, null);

        Assert.False(second.Succeeded);
        Assert.Equal(ApiError.InvalidCode, second.ErrorCode);
    }

    [Fact]
    public async Task A_code_that_was_never_issued_is_invalid()
    {
        var outcome = await _service.PairAsync("12345678", null);

        Assert.Equal(ApiError.InvalidCode, outcome.ErrorCode);
        Assert.False(_service.IsPaired());
    }

    [Fact]
    public async Task A_code_is_valid_for_just_under_ten_minutes_and_expired_at_exactly_ten()
    {
        var code = _issuer.Issue().Digits;

        _time.Advance(TimeSpan.FromMinutes(10) - TimeSpan.FromMilliseconds(1));
        var justInTime = await _service.PairAsync(code, null);

        var again = _issuer.Issue().Digits;
        _time.Advance(TimeSpan.FromMinutes(10));
        var late = await _service.PairAsync(again, null);

        Assert.True(justInTime.Succeeded);
        Assert.False(late.Succeeded);
        Assert.Equal(ApiError.CodeExpired, late.ErrorCode);
    }

    [Fact]
    public async Task An_expired_wrong_code_is_invalid_not_expired_and_neither_counts_as_a_failure()
    {
        var code = _issuer.Issue().Digits;
        _time.Advance(TimeSpan.FromMinutes(11));

        var wrong = await _service.PairAsync(Wrong(code), null);
        var right = await _service.PairAsync(code, null);

        Assert.Equal(ApiError.InvalidCode, wrong.ErrorCode);
        Assert.Equal(ApiError.CodeExpired, right.ErrorCode);
        Assert.Equal(0, _store.Read().CodeFailures);
    }

    [Fact]
    public async Task Many_attempts_at_an_expired_code_never_lock_it_out_or_pair()
    {
        var code = _issuer.Issue().Digits;
        _time.Advance(TimeSpan.FromMinutes(11));

        for (var i = 0; i < 10; i++)
        {
            Assert.Equal(ApiError.InvalidCode, (await _service.PairAsync(Wrong(code), null)).ErrorCode);
        }

        Assert.Equal(ApiError.CodeExpired, (await _service.PairAsync(code, null)).ErrorCode);
    }

    [Fact]
    public async Task Issuing_a_second_code_voids_the_first()
    {
        var first = _issuer.Issue().Digits;
        var second = _issuer.Issue().Digits;
        Assert.NotEqual(first, second);

        var withFirst = await _service.PairAsync(first, null);
        var withSecond = await _service.PairAsync(second, null);

        Assert.False(withFirst.Succeeded);
        Assert.True(withSecond.Succeeded);
    }

    [Fact]
    public async Task Four_wrong_codes_then_the_right_one_still_pairs()
    {
        var code = _issuer.Issue().Digits;

        for (var i = 0; i < 4; i++)
        {
            Assert.Equal(ApiError.InvalidCode, (await _service.PairAsync(Wrong(code), null)).ErrorCode);
        }

        Assert.True((await _service.PairAsync(code, null)).Succeeded);
    }

    [Fact]
    public async Task The_fifth_wrong_code_locks_and_the_right_one_is_then_refused()
    {
        var code = _issuer.Issue().Digits;

        for (var i = 0; i < 4; i++)
        {
            await _service.PairAsync(Wrong(code), null);
        }

        var fifth = await _service.PairAsync(Wrong(code), null);
        var correct = await _service.PairAsync(code, null);
        var wrongAgain = await _service.PairAsync(Wrong(code), null);

        Assert.Equal(ApiError.TooManyAttempts, fifth.ErrorCode);
        Assert.Equal(ApiError.TooManyAttempts, correct.ErrorCode);
        Assert.Equal(ApiError.TooManyAttempts, wrongAgain.ErrorCode);
        Assert.False(_service.IsPaired());
    }

    [Fact]
    public async Task A_new_code_clears_the_lock()
    {
        var code = _issuer.Issue().Digits;

        for (var i = 0; i < 5; i++)
        {
            await _service.PairAsync(Wrong(code), null);
        }

        var fresh = _issuer.Issue().Digits;

        Assert.True((await _service.PairAsync(fresh, null)).Succeeded);
    }

    [Fact]
    public async Task A_new_code_starts_its_own_count_of_wrong_attempts_from_zero()
    {
        var old = _issuer.Issue().Digits;

        for (var i = 0; i < 5; i++)
        {
            await _service.PairAsync(Wrong(old), null);
        }

        var fresh = _issuer.Issue().Digits;

        for (var i = 0; i < 4; i++)
        {
            Assert.Equal(ApiError.InvalidCode, (await _service.PairAsync(Wrong(fresh), null)).ErrorCode);
        }

        Assert.True((await _service.PairAsync(fresh, null)).Succeeded);
    }

    [Fact]
    public async Task The_attempt_limit_is_a_setting()
    {
        var options = new PrintAgentOptions { PairingMaxFailedAttempts = 2 };
        var service = new PairingService(_store, _time, options);
        var code = new PairingCodeIssuer(_store, _time, options).Issue().Digits;

        Assert.Equal(ApiError.InvalidCode, (await service.PairAsync(Wrong(code), null)).ErrorCode);
        Assert.Equal(ApiError.TooManyAttempts, (await service.PairAsync(Wrong(code), null)).ErrorCode);
    }

    [Fact]
    public async Task Parallel_guesses_cannot_get_past_the_attempt_limit()
    {
        var code = _issuer.Issue().Digits;

        var outcomes = await Task.WhenAll(Enumerable.Range(0, 20).Select(_ => _service.PairAsync(Wrong(code), null)));

        Assert.Equal(4, outcomes.Count(outcome => outcome.ErrorCode == ApiError.InvalidCode));
        Assert.Equal(16, outcomes.Count(outcome => outcome.ErrorCode == ApiError.TooManyAttempts));
        Assert.Equal(5, _store.Read().CodeFailures);
    }

    [Fact]
    public async Task Pairing_again_replaces_the_token_and_the_old_one_stops_working()
    {
        var first = await _service.PairAsync(_issuer.Issue().Digits, null);
        var second = await _service.PairAsync(_issuer.Issue().Digits, null);

        Assert.Equal(TokenCheck.Mismatch, _service.ValidateToken("Bearer " + first.Token));
        Assert.Equal(TokenCheck.Valid, _service.ValidateToken("Bearer " + second.Token));
    }

    [Fact]
    public async Task Unpairing_revokes_the_token_and_voids_an_unused_code()
    {
        var outcome = await _service.PairAsync(_issuer.Issue().Digits, null);
        var unused = _issuer.Issue().Digits;

        _service.Unpair();

        Assert.Equal(TokenCheck.Unpaired, _service.ValidateToken("Bearer " + outcome.Token));
        Assert.False(_service.IsPaired());
        Assert.Equal(ApiError.InvalidCode, (await _service.PairAsync(unused, null)).ErrorCode);
    }

    [Theory]
    [InlineData(null, TokenCheck.Missing)]
    [InlineData("", TokenCheck.Missing)]
    [InlineData("   ", TokenCheck.Missing)]
    [InlineData("Bearer", TokenCheck.Malformed)]
    [InlineData("Bearer ", TokenCheck.Malformed)]
    [InlineData("Basic dXNlcjpwYXNz", TokenCheck.Malformed)]
    [InlineData("Bearer short", TokenCheck.Malformed)]
    [InlineData("Bearer  AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA", TokenCheck.Malformed)]
    [InlineData("Bearer AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=", TokenCheck.Malformed)]
    [InlineData("Bearer AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA+", TokenCheck.Malformed)]
    public void Malformed_or_missing_credentials_are_told_apart_without_touching_the_hash(string? header, TokenCheck expected)
    {
        Assert.Equal(expected, _service.ValidateToken(header));
    }

    [Fact]
    public async Task A_well_formed_token_before_anyone_has_paired_is_unpaired_and_a_wrong_one_after_is_a_mismatch()
    {
        var wellFormed = "Bearer " + new string('A', 43);

        Assert.Equal(TokenCheck.Unpaired, _service.ValidateToken(wellFormed));

        await _service.PairAsync(_issuer.Issue().Digits, null);

        Assert.Equal(TokenCheck.Mismatch, _service.ValidateToken(wellFormed));
    }

    [Fact]
    public async Task The_scheme_is_case_insensitive()
    {
        var token = (await _service.PairAsync(_issuer.Issue().Digits, null)).Token;

        Assert.Equal(TokenCheck.Valid, _service.ValidateToken("bearer " + token));
        Assert.Equal(TokenCheck.Valid, _service.ValidateToken("BEARER " + token));
    }

    [Fact]
    public async Task The_stored_row_holds_neither_the_code_nor_the_token_in_any_form()
    {
        var code = _issuer.Issue().Digits;
        var duringCode = Everything(_store.Read());
        var token = (await _service.PairAsync(code, "Till 1")).Token!;
        var afterPairing = Everything(_store.Read());

        foreach (var haystack in new[] { duringCode, afterPairing })
        {
            foreach (var secret in new[] { code, Secrets.FormatCode(code), token })
            {
                Assert.False(Contains(haystack, Encoding.ASCII.GetBytes(secret)), $"ASCII form of a {secret.Length}-character secret found");
                Assert.False(Contains(haystack, Encoding.Unicode.GetBytes(secret)), $"UTF-16 form of a {secret.Length}-character secret found");
            }
        }

        Assert.Equal(32, _store.Read().TokenHash!.Length);
        Assert.Equal(32, _store.Read().CodeHash!.Length);
        Assert.Equal(Secrets.SaltBytes, _store.Read().CodeSalt!.Length);
    }

    [Fact]
    public void Two_codes_get_different_salts_so_equal_codes_would_not_share_a_hash()
    {
        _issuer.Issue();
        var first = _store.Read().CodeSalt!;
        _issuer.Issue();

        Assert.NotEqual(first, _store.Read().CodeSalt);
    }

    [Theory]
    [InlineData(43, true)]
    [InlineData(42, false)]
    [InlineData(44, false)]
    public void A_token_has_exactly_43_characters(int length, bool expected)
    {
        Assert.Equal(expected, Secrets.HasTokenShape(new string('A', length)));
    }

    [Theory]
    [InlineData('+')]
    [InlineData('/')]
    [InlineData('=')]
    [InlineData(' ')]
    [InlineData('é')]
    public void A_token_character_outside_the_base64url_alphabet_is_malformed(char bad)
    {
        Assert.False(Secrets.HasTokenShape(new string('A', 42) + bad));
        Assert.True(Secrets.HasTokenShape(new string('A', 41) + "-_"));
    }

    [Fact]
    public void Tokens_are_unique_and_hash_to_32_bytes()
    {
        var tokens = Enumerable.Range(0, 50).Select(_ => Secrets.NewToken()).ToList();

        Assert.Equal(50, tokens.Distinct().Count());
        Assert.All(tokens, token => Assert.True(Secrets.HasTokenShape(token)));
        Assert.Equal(32, Secrets.HashToken(tokens[0]).Length);
    }

    private static byte[] Everything(PairingRow row) =>
    [
        .. row.TokenHash ?? [],
        .. row.CodeHash ?? [],
        .. row.CodeSalt ?? [],
        .. Encoding.UTF8.GetBytes(row.ClientName ?? string.Empty),
        .. Encoding.UTF8.GetBytes(row.CodeState ?? string.Empty),
    ];

    private static bool Contains(byte[] haystack, byte[] needle) =>
        haystack.AsSpan().IndexOf(needle) >= 0;
}
