using System.Net;
using System.Net.Http.Json;
using System.Text.Json;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.DependencyInjection;

namespace FlexiPOS.PrintAgent.Tests.Printers;

public class DiscoveryTests
{
    private static async Task<JsonElement> Body(HttpResponseMessage response)
    {
        using var document = JsonDocument.Parse(await response.Content.ReadAsStringAsync());

        return document.RootElement.Clone();
    }

    // AC-13

    [Fact]
    public async Task Two_installed_printers_are_listed_with_name_default_flag_and_driver()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        factory.Spooler.Install("EPSON TM-T82III Receipt", isDefault: true, driver: "EPSON TM-T82III Receipt5")
            .Install("Microsoft Print to PDF", driver: "Microsoft Print To PDF");
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.GetAsync("/v1/discovered-printers");
        var body = await Body(response);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        var printers = body.GetProperty("printers").EnumerateArray().ToList();
        Assert.Equal(2, printers.Count);
        Assert.Equal("EPSON TM-T82III Receipt", printers[0].GetProperty("name").GetString());
        Assert.True(printers[0].GetProperty("is_default").GetBoolean());
        Assert.Equal("EPSON TM-T82III Receipt5", printers[0].GetProperty("driver_name").GetString());
        Assert.Equal("Microsoft Print to PDF", printers[1].GetProperty("name").GetString());
        Assert.False(printers[1].GetProperty("is_default").GetBoolean());
        Assert.Equal("Microsoft Print To PDF", printers[1].GetProperty("driver_name").GetString());
        Assert.Equal(3, printers[0].EnumerateObject().Count());
        Assert.Single(body.EnumerateObject());
    }

    [Fact]
    public async Task With_none_installed_the_list_is_empty_and_the_status_is_200_not_an_error()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.GetAsync("/v1/discovered-printers");
        var body = await Body(response);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Empty(body.GetProperty("printers").EnumerateArray());
    }

    [Fact]
    public async Task A_host_without_a_spooler_lists_nothing()
    {
        // The non-Windows implementation, injected: no non-Windows runner exists, so the operating-system
        // selection itself is not exercised (plan C-9).
        await using var factory = new AgentFactory(IPAddress.Loopback)
            .Configure(services => services.AddSingleton<ISpooler>(new UnavailableSpooler()));
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.GetAsync("/v1/discovered-printers");

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Empty((await Body(response)).GetProperty("printers").EnumerateArray());
    }

    [Fact]
    public async Task Discovery_needs_the_token()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        factory.Spooler.Install("EPSON TM-T82III Receipt");

        var response = await factory.CreateClient().GetAsync("/v1/discovered-printers");

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.DoesNotContain("EPSON", await response.Content.ReadAsStringAsync());
    }

    [Fact]
    public async Task Every_test_host_uses_the_fake_spooler_never_the_real_one()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var spooler = factory.Services.GetRequiredService<ISpooler>();

        Assert.Same(factory.Spooler, spooler);
    }

    // AC-15 (registration part)

    [Theory]
    [InlineData("usb")]
    [InlineData("os_driver")]
    public async Task A_discovered_printer_can_be_registered_by_its_windows_name(string connection)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        factory.Spooler.Install("EPSON TM-T82III Receipt", isDefault: true);
        var client = (await Paired.PairAsync(factory)).Client;
        var discovered = (await Body(await client.GetAsync("/v1/discovered-printers"))).GetProperty("printers")[0].GetProperty("name").GetString();

        var response = await client.PutAsJsonAsync("/v1/printers/receipt-1", new { name = "Receipt", type = "receipt", connection, address = discovered });

        Assert.Equal(HttpStatusCode.Created, response.StatusCode);
        Assert.Equal("EPSON TM-T82III Receipt", (await Body(response)).GetProperty("address").GetString());
    }

    [Theory]
    [InlineData("usb")]
    [InlineData("os_driver")]
    public async Task A_name_that_no_installed_printer_has_is_still_accepted_because_the_printer_may_be_unplugged(string connection)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        factory.Spooler.Install("Some other printer");
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.PutAsJsonAsync("/v1/printers/p1", new { name = "Receipt", type = "receipt", connection, address = "EPSON TM-T20 (unplugged)" });

        Assert.Equal(HttpStatusCode.Created, response.StatusCode);
        Assert.Equal("unknown", (await Body(response)).GetProperty("status").GetString());
    }
}
