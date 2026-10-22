using System.Security.Cryptography;
using System.Text;
using Microsoft.AspNetCore.WebUtilities;

namespace FlexiPOS.PrintAgent.Pairing;

/// <summary>
/// Everything cryptographic about pairing (A-15). Tokens are 256 random bits and are stored as a plain
/// SHA-256: a random 256-bit value needs no slow hash. Codes have only 10^8 values, so they are stored
/// as salted PBKDF2, which slows an offline guess but cannot prevent one (see the plan, answer 1: the
/// real control is the data directory's ACL).
/// </summary>
internal static class Secrets
{
    public const int TokenLength = 43;
    public const int CodeDigits = 8;
    public const int Pbkdf2Iterations = 100_000;
    public const int SaltBytes = 16;

    private const int TokenBytes = 32;
    private const int HashBytes = 32;

    public static string NewToken() => WebEncoders.Base64UrlEncode(RandomNumberGenerator.GetBytes(TokenBytes));

    public static byte[] HashToken(string token) => SHA256.HashData(Encoding.UTF8.GetBytes(token));

    /// <summary>True for exactly 43 characters of <c>A-Za-z0-9_-</c>, the shape of every token this agent issues.</summary>
    public static bool HasTokenShape(ReadOnlySpan<char> token)
    {
        if (token.Length != TokenLength)
        {
            return false;
        }

        foreach (var c in token)
        {
            if (!(char.IsAsciiLetterOrDigit(c) || c is '_' or '-'))
            {
                return false;
            }
        }

        return true;
    }

    /// <summary>Eight uniformly random decimal digits, leading zeros kept.</summary>
    public static string NewCode() =>
        RandomNumberGenerator.GetInt32(0, 100_000_000).ToString("D8", System.Globalization.CultureInfo.InvariantCulture);

    public static byte[] NewSalt() => RandomNumberGenerator.GetBytes(SaltBytes);

    public static byte[] HashCode(string code, byte[] salt) =>
        Rfc2898DeriveBytes.Pbkdf2(Encoding.UTF8.GetBytes(code), salt, Pbkdf2Iterations, HashAlgorithmName.SHA256, HashBytes);

    public static bool SameBytes(byte[] left, byte[] right) => CryptographicOperations.FixedTimeEquals(left, right);

    /// <summary>"1234-5678" for display.</summary>
    public static string FormatCode(string code) => $"{code[..4]}-{code[4..]}";

    /// <summary>
    /// Accepts <c>12345678</c> or <c>1234-5678</c> (one hyphen after the fourth digit, D-24) and returns the
    /// eight digits; null for anything else, so no surrounding space, no other separator, no other length.
    /// </summary>
    public static string? NormalizeCode(string? submitted)
    {
        if (submitted is null)
        {
            return null;
        }

        var digits = submitted.Length == CodeDigits + 1 && submitted[4] == '-'
            ? submitted.Remove(4, 1)
            : submitted;

        return digits.Length == CodeDigits && digits.All(char.IsAsciiDigit) ? digits : null;
    }
}
