using System.Net;
using System.Net.Sockets;

namespace FlexiPOS.PrintAgent.Printers;

/// <summary>
/// Which addresses a network printer may have (D-11). The agent writes caller-chosen bytes to a caller-chosen
/// host, so a leaked token must not turn the till into a port-writer to the internet or to the till's own services.
/// </summary>
internal interface IPrinterAddressPolicy
{
    bool IsAllowed(IPAddress address);
}

/// <summary>
/// 10/8, 172.16/12 and 192.168/16. Loopback (127/8) only when <c>PrintAgent:AllowLoopbackPrinterAddresses</c> is
/// set, which only tests do. An IPv4-mapped IPv6 address is unwrapped first so <c>::ffff:8.8.8.8</c> cannot get past
/// a check written for IPv4; every other IPv6 address is refused.
/// </summary>
internal sealed class PrivateNetworkAddressPolicy(PrintAgentOptions options) : IPrinterAddressPolicy
{
    public bool IsAllowed(IPAddress address)
    {
        if (address.IsIPv4MappedToIPv6)
        {
            address = address.MapToIPv4();
        }

        if (address.AddressFamily != AddressFamily.InterNetwork)
        {
            return false;
        }

        var bytes = address.GetAddressBytes();

        return bytes[0] == 10
            || (bytes[0] == 172 && bytes[1] is >= 16 and <= 31)
            || (bytes[0] == 192 && bytes[1] == 168)
            || (bytes[0] == 127 && options.AllowLoopbackPrinterAddresses);
    }
}

/// <summary>Turns a hostname into addresses. A seam, so no test resolves a real name.</summary>
internal interface IHostResolver
{
    Task<IPAddress[]> ResolveAsync(string host, CancellationToken ct);
}

internal sealed class SystemHostResolver : IHostResolver
{
    public Task<IPAddress[]> ResolveAsync(string host, CancellationToken ct) => Dns.GetHostAddressesAsync(host, ct);
}
