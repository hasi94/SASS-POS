using System.Globalization;
using System.Net;
using System.Net.Sockets;

namespace FlexiPOS.PrintAgent.Printers;

/// <summary>Why an address string could not be used. Maps to a detail code in a 422.</summary>
public enum AddressProblem
{
    Required,
    Malformed,
    PortOutOfRange,
    Ipv6,
}

/// <summary>
/// A network printer address, <c>host</c> or <c>host:port</c> (contract: PUT /v1/printers). The host is either
/// an IPv4 literal (<see cref="Literal"/> set) or an RFC 1123 hostname. The port defaults to 9100.
/// </summary>
internal sealed record PrinterAddress(string Host, int Port, IPAddress? Literal)
{
    public const int DefaultPort = 9100;

    /// <summary>The stored and returned form: <c>host:port</c>.</summary>
    public string Normalised => $"{Host}:{Port}";

    public static bool TryParse(string? text, out PrinterAddress? address, out AddressProblem problem)
    {
        address = null;
        problem = AddressProblem.Malformed;

        if (string.IsNullOrWhiteSpace(text))
        {
            problem = AddressProblem.Required;

            return false;
        }

        if (text != text.Trim() || text.Any(char.IsControl))
        {
            return false;
        }

        // IPv6 has more than one colon or a bracket. It is refused (the contract accepts IPv4 only), but a
        // string that is not even an IPv6 address is malformed rather than merely disallowed.
        if (text.StartsWith('[') || text.Count(c => c == ':') > 1)
        {
            problem = LooksLikeIpv6(text) ? AddressProblem.Ipv6 : AddressProblem.Malformed;

            return false;
        }

        var colon = text.IndexOf(':');
        var host = colon < 0 ? text : text[..colon];
        var port = DefaultPort;

        if (colon >= 0)
        {
            var portText = text[(colon + 1)..];

            if (portText.Length == 0 || portText.Length > 5 || !portText.All(char.IsAsciiDigit))
            {
                return false;
            }

            port = int.Parse(portText, CultureInfo.InvariantCulture);

            if (port is < 1 or > 65535)
            {
                problem = AddressProblem.PortOutOfRange;

                return false;
            }
        }

        if (host.Length > 0 && host.All(c => char.IsAsciiDigit(c) || c == '.'))
        {
            // Numbers and dots only: it must be a full dotted quad. IPAddress.TryParse("1") succeeds
            // (it reads 0.0.0.1), which is not what anyone typing a printer address means.
            if (!TryParseDottedQuad(host, out var literal))
            {
                return false;
            }

            address = new PrinterAddress(literal!.ToString(), port, literal);

            return true;
        }

        if (!IsHostname(host))
        {
            return false;
        }

        address = new PrinterAddress(host.ToLowerInvariant(), port, null);

        return true;
    }

    private static bool LooksLikeIpv6(string text)
    {
        var inner = text;

        if (text.StartsWith('['))
        {
            var close = text.IndexOf(']');

            if (close < 0)
            {
                return false;
            }

            inner = text[1..close];
        }

        return IPAddress.TryParse(inner, out var parsed) && parsed.AddressFamily == AddressFamily.InterNetworkV6;
    }

    private static bool TryParseDottedQuad(string text, out IPAddress? address)
    {
        address = null;
        var parts = text.Split('.');

        if (parts.Length != 4)
        {
            return false;
        }

        var octets = new byte[4];

        for (var i = 0; i < 4; i++)
        {
            var part = parts[i];

            // No empty part, no more than three digits, and no leading zero (010 reads as octal in places).
            if (part.Length is 0 or > 3 || (part.Length > 1 && part[0] == '0') || !byte.TryParse(part, NumberStyles.None, CultureInfo.InvariantCulture, out octets[i]))
            {
                return false;
            }
        }

        address = new IPAddress(octets);

        return true;
    }

    /// <summary>RFC 1123: labels of 1 to 63 letters, digits and hyphens, none starting or ending with a hyphen, at most 253 characters in all, and not all-numeric at the end.</summary>
    private static bool IsHostname(string host)
    {
        if (host.Length is 0 or > 253)
        {
            return false;
        }

        var labels = host.Split('.');

        foreach (var label in labels)
        {
            if (label.Length is 0 or > 63 || label[0] == '-' || label[^1] == '-' || !label.All(c => char.IsAsciiLetterOrDigit(c) || c == '-'))
            {
                return false;
            }
        }

        return !labels[^1].All(char.IsAsciiDigit);
    }
}
