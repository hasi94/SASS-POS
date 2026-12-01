using System.Net;
using FlexiPOS.PrintAgent.Printers;

namespace FlexiPOS.PrintAgent.Tests.Printers;

public class AddressPolicyTests
{
    private static PrivateNetworkAddressPolicy Policy(bool allowLoopback = false) =>
        new(new PrintAgentOptions { AllowLoopbackPrinterAddresses = allowLoopback });

    [Theory]
    [InlineData("10.0.0.1")]
    [InlineData("10.255.255.254")]
    [InlineData("172.16.0.1")]
    [InlineData("172.31.255.254")]
    [InlineData("192.168.0.1")]
    [InlineData("192.168.255.254")]
    public void Private_ranges_are_allowed(string address)
    {
        Assert.True(Policy().IsAllowed(IPAddress.Parse(address)));
    }

    [Theory]
    [InlineData("8.8.8.8")]
    [InlineData("1.1.1.1")]
    [InlineData("172.15.255.255")]
    [InlineData("172.32.0.1")]
    [InlineData("192.167.1.1")]
    [InlineData("192.169.1.1")]
    [InlineData("11.0.0.1")]
    [InlineData("9.255.255.255")]
    [InlineData("169.254.1.1")]
    [InlineData("224.0.0.1")]
    [InlineData("239.255.255.250")]
    [InlineData("255.255.255.255")]
    [InlineData("0.0.0.0")]
    [InlineData("100.64.0.1")]
    public void Public_link_local_multicast_and_other_ranges_are_refused(string address)
    {
        Assert.False(Policy().IsAllowed(IPAddress.Parse(address)));
    }

    [Theory]
    [InlineData("127.0.0.1")]
    [InlineData("127.1.2.3")]
    public void Loopback_is_refused_unless_the_test_flag_is_set(string address)
    {
        Assert.False(Policy(allowLoopback: false).IsAllowed(IPAddress.Parse(address)));
        Assert.True(Policy(allowLoopback: true).IsAllowed(IPAddress.Parse(address)));
    }

    [Fact]
    public void The_loopback_flag_does_not_widen_anything_else()
    {
        Assert.False(Policy(allowLoopback: true).IsAllowed(IPAddress.Parse("8.8.8.8")));
        Assert.False(Policy(allowLoopback: true).IsAllowed(IPAddress.IPv6Loopback));
    }

    [Theory]
    [InlineData("::1")]
    [InlineData("fe80::1")]
    [InlineData("fd00::1")]
    [InlineData("2001:db8::1")]
    [InlineData("::")]
    public void Ipv6_is_refused(string address)
    {
        Assert.False(Policy(allowLoopback: true).IsAllowed(IPAddress.Parse(address)));
    }

    [Fact]
    public void An_ipv4_mapped_ipv6_address_is_judged_as_the_ipv4_address_it_wraps()
    {
        Assert.True(Policy().IsAllowed(IPAddress.Parse("::ffff:192.168.1.5")));
        Assert.False(Policy().IsAllowed(IPAddress.Parse("::ffff:8.8.8.8")));
        Assert.False(Policy().IsAllowed(IPAddress.Parse("::ffff:127.0.0.1")));
        Assert.True(Policy(allowLoopback: true).IsAllowed(IPAddress.Parse("::ffff:127.0.0.1")));
    }

    // Parsing

    [Theory]
    [InlineData("192.168.1.50", "192.168.1.50:9100")]
    [InlineData("192.168.1.50:9101", "192.168.1.50:9101")]
    [InlineData("10.0.0.1:1", "10.0.0.1:1")]
    [InlineData("10.0.0.1:65535", "10.0.0.1:65535")]
    [InlineData("printer", "printer:9100")]
    [InlineData("Printer-1.Shop.LOCAL", "printer-1.shop.local:9100")]
    [InlineData("kitchen.lan:9200", "kitchen.lan:9200")]
    [InlineData("a", "a:9100")]
    public void Valid_addresses_are_normalised_to_host_and_port(string text, string expected)
    {
        Assert.True(PrinterAddress.TryParse(text, out var address, out _));
        Assert.Equal(expected, address!.Normalised);
    }

    [Theory]
    [InlineData("192.168.1.50", true)]
    [InlineData("printer", false)]
    public void An_ipv4_literal_is_recognised_as_one_and_a_name_is_not(string text, bool literal)
    {
        PrinterAddress.TryParse(text, out var address, out _);

        Assert.Equal(literal, address!.Literal is not null);
    }

    [Theory]
    [InlineData("", AddressProblem.Required)]
    [InlineData("   ", AddressProblem.Required)]
    [InlineData(null, AddressProblem.Required)]
    [InlineData("1", AddressProblem.Malformed)]            // IPAddress.TryParse("1") succeeds; this must not
    [InlineData("192.168.1", AddressProblem.Malformed)]
    [InlineData("192.168.1.1.1", AddressProblem.Malformed)]
    [InlineData("256.1.1.1", AddressProblem.Malformed)]
    [InlineData("999.1.1.1", AddressProblem.Malformed)]
    [InlineData("010.0.0.1", AddressProblem.Malformed)]
    [InlineData("192.168..1", AddressProblem.Malformed)]
    [InlineData("0x7f.0.0.1", AddressProblem.Malformed)]
    [InlineData("192.168.1.1:", AddressProblem.Malformed)]
    [InlineData("192.168.1.1:abc", AddressProblem.Malformed)]
    [InlineData("192.168.1.1:-1", AddressProblem.Malformed)]
    [InlineData("192.168.1.1:123456", AddressProblem.Malformed)]
    [InlineData(":9100", AddressProblem.Malformed)]
    [InlineData("not a host", AddressProblem.Malformed)]
    [InlineData("-bad.example", AddressProblem.Malformed)]
    [InlineData("bad-.example", AddressProblem.Malformed)]
    [InlineData("bad..example", AddressProblem.Malformed)]
    [InlineData("under_score", AddressProblem.Malformed)]
    [InlineData("host.123", AddressProblem.Malformed)]
    [InlineData("http://192.168.1.1", AddressProblem.Malformed)]
    [InlineData("192.168.1.1/24", AddressProblem.Malformed)]
    [InlineData(" 192.168.1.1", AddressProblem.Malformed)]
    [InlineData("192.168.1.1 ", AddressProblem.Malformed)]
    [InlineData("192.168.1.1:9100:1", AddressProblem.Malformed)]
    [InlineData("192.168.1.1:0", AddressProblem.PortOutOfRange)]
    [InlineData("192.168.1.1:65536", AddressProblem.PortOutOfRange)]
    [InlineData("::1", AddressProblem.Ipv6)]
    [InlineData("[::1]:9100", AddressProblem.Ipv6)]
    [InlineData("[fe80::1]", AddressProblem.Ipv6)]
    [InlineData("fe80::1", AddressProblem.Ipv6)]
    [InlineData("2001:db8::1", AddressProblem.Ipv6)]
    [InlineData("[not-an-address]:9100", AddressProblem.Malformed)]
    [InlineData("a:b:c", AddressProblem.Malformed)]
    public void Bad_addresses_are_refused_with_the_reason(string? text, AddressProblem expected)
    {
        Assert.False(PrinterAddress.TryParse(text, out var address, out var problem));
        Assert.Null(address);
        Assert.Equal(expected, problem);
    }

    [Fact]
    public void A_hostname_over_253_characters_or_a_label_over_63_is_refused()
    {
        var longLabel = new string('a', 64) + ".lan";
        var longName = string.Join('.', Enumerable.Repeat(new string('a', 60), 5));

        Assert.False(PrinterAddress.TryParse(longLabel, out _, out _));
        Assert.False(PrinterAddress.TryParse(longName, out _, out _));
        Assert.True(PrinterAddress.TryParse(new string('a', 63) + ".lan", out _, out _));
    }
}
