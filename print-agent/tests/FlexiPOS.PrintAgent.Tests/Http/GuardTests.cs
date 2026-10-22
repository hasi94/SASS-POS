using System.Net;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Logging;

namespace FlexiPOS.PrintAgent.Tests.Http;

/// <summary>Test-harness guards (AC-46) and the request guards of AC-12.</summary>
public class GuardTests
{
    [Fact]
    public async Task Every_agent_factory_keeps_its_data_in_a_directory_under_the_temp_path()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var options = factory.Services.GetRequiredService<PrintAgentOptions>();

        Assert.Equal(Path.GetFullPath(factory.DataDirectory), options.EffectiveDataDirectory);
        Assert.StartsWith(Path.GetFullPath(TempDirectory.Root) + Path.DirectorySeparatorChar, options.EffectiveDataDirectory);
        Assert.StartsWith(Path.GetFullPath(Path.GetTempPath()), options.EffectiveDataDirectory);
        Assert.NotEqual(PrintAgentOptions.DefaultDataDirectory, options.EffectiveDataDirectory);
    }

    [Fact]
    public void An_unconfigured_options_object_points_at_program_data()
    {
        // The control for the test above: the default really is under %ProgramData%, so
        // "not equal to the default" is a meaningful assertion.
        var unconfigured = new PrintAgentOptions();

        Assert.Equal(PrintAgentOptions.DefaultDataDirectory, unconfigured.EffectiveDataDirectory);
        Assert.EndsWith(Path.Combine("FlexiPOS", "PrintAgent"), unconfigured.EffectiveDataDirectory);
    }

    [Fact]
    public async Task Two_agent_factories_never_share_a_data_directory()
    {
        await using var first = new AgentFactory(IPAddress.Loopback);
        await using var second = new AgentFactory(IPAddress.Loopback);

        Assert.NotEqual(first.DataDirectory, second.DataDirectory);
    }

    [Fact]
    public async Task The_factory_removes_its_data_directory_when_disposed()
    {
        string directory;

        await using (var factory = new AgentFactory(IPAddress.Loopback))
        {
            directory = factory.DataDirectory;
            Directory.CreateDirectory(directory);
            File.WriteAllText(Path.Combine(directory, "marker.txt"), "x");
            _ = factory.CreateClient();
        }

        Assert.False(Directory.Exists(directory));
    }

    [Fact]
    public async Task A_directory_the_factory_was_pointed_at_is_left_alone()
    {
        using var owned = new TempDirectory();
        File.WriteAllText(Path.Combine(owned.FullPath, "marker.txt"), "x");

        await using (var factory = new AgentFactory(IPAddress.Loopback).UseDataDirectory(owned.FullPath))
        {
            _ = factory.CreateClient();
        }

        Assert.True(File.Exists(Path.Combine(owned.FullPath, "marker.txt")));
    }

    [Fact]
    public async Task Configuration_after_the_host_is_built_is_refused()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        _ = factory.CreateClient();

        Assert.Throws<InvalidOperationException>(() => factory.With("PrintAgent:MaxAttempts", "3"));
    }

    [Fact]
    public async Task Settings_given_to_the_factory_reach_the_options_the_host_uses()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback)
            .With("PrintAgent:MaxAttempts", "3")
            .With("PrintAgent:RetryDelaysSeconds:0", "1")
            .With("PrintAgent:RetryDelaysSeconds:1", "2");

        var options = factory.Services.GetRequiredService<PrintAgentOptions>();

        Assert.Equal(3, options.EffectiveMaxAttempts);
        Assert.Equal([1, 2], options.EffectiveRetryDelaysSeconds);
    }

    [Fact]
    public async Task The_captured_log_sees_entries_below_the_shipped_Information_floor()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        await factory.CreateClient().GetAsync("/health");

        Assert.Contains(factory.Logs.Entries, entry => entry.Level < LogLevel.Information);
    }

    [Fact]
    public async Task The_remote_address_can_change_between_requests()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();

        Assert.Equal(HttpStatusCode.OK, (await client.GetAsync("/health")).StatusCode);

        factory.RemoteAddress = IPAddress.Parse("192.168.1.20");

        Assert.Equal(HttpStatusCode.Forbidden, (await client.GetAsync("/health")).StatusCode);
    }
}
