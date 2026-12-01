using Microsoft.Extensions.Configuration;

namespace FlexiPOS.PrintAgent.Tests.Http;

public class OptionsTests
{
    [Fact]
    public void Defaults_match_the_contract()
    {
        var options = new PrintAgentOptions();

        Assert.Equal(9631, options.Port);
        Assert.Equal(TimeSpan.FromMinutes(10), options.PairingCodeLifetime);
        Assert.Equal(5, options.EffectivePairingMaxFailedAttempts);
        Assert.Equal(1_048_576, options.EffectiveMaxRequestBodyBytes);
        Assert.Equal(1000, options.EffectiveMaxPendingJobsPerPrinter);
        Assert.Equal(6, options.EffectiveMaxAttempts);
        Assert.Equal([2, 5, 15, 60, 300], options.EffectiveRetryDelaysSeconds);
        Assert.Equal(TimeSpan.FromSeconds(30), options.ProbeInterval);
        Assert.Equal(TimeSpan.FromSeconds(5), options.ConnectTimeout);
        Assert.Equal(TimeSpan.FromSeconds(10), options.WriteTimeout);
        Assert.Equal(TimeSpan.FromHours(24), options.ContentRetention);
        Assert.Equal(TimeSpan.FromDays(30), options.RecordRetention);
        Assert.False(options.AllowLoopbackPrinterAddresses);
    }

    [Fact]
    public void An_empty_or_missing_delay_list_falls_back_to_the_default()
    {
        Assert.Equal([2, 5, 15, 60, 300], new PrintAgentOptions { RetryDelaysSeconds = [] }.EffectiveRetryDelaysSeconds);
        Assert.Equal([2, 5, 15, 60, 300], new PrintAgentOptions { RetryDelaysSeconds = null }.EffectiveRetryDelaysSeconds);
    }

    [Fact]
    public void Configured_delays_replace_the_default_instead_of_being_appended_to_it()
    {
        // The configuration binder appends to a pre-filled array. RetryDelaysSeconds has no
        // initializer for exactly that reason; this fails if someone gives it one.
        var configuration = new ConfigurationBuilder()
            .AddInMemoryCollection(new Dictionary<string, string?>
            {
                ["PrintAgent:RetryDelaysSeconds:0"] = "1",
                ["PrintAgent:RetryDelaysSeconds:1"] = "3",
            })
            .Build();

        var options = configuration.GetSection(PrintAgentOptions.Section).Get<PrintAgentOptions>()!;

        Assert.Equal([1, 3], options.EffectiveRetryDelaysSeconds);
    }

    [Fact]
    public void A_blank_data_directory_means_the_default_and_a_set_one_is_made_absolute()
    {
        Assert.Equal(PrintAgentOptions.DefaultDataDirectory, new PrintAgentOptions { DataDirectory = "  " }.EffectiveDataDirectory);
        Assert.True(Path.IsPathRooted(new PrintAgentOptions { DataDirectory = "relative" }.EffectiveDataDirectory));
    }

    [Theory]
    [InlineData(0)]
    [InlineData(-3)]
    public void Non_positive_limits_fall_back_to_the_default(int value)
    {
        var options = new PrintAgentOptions
        {
            MaxAttempts = value,
            PairingMaxFailedAttempts = value,
            ProbeIntervalSeconds = value,
            WriteTimeoutSeconds = value,
        };

        Assert.Equal(6, options.EffectiveMaxAttempts);
        Assert.Equal(5, options.EffectivePairingMaxFailedAttempts);
        Assert.Equal(TimeSpan.FromSeconds(30), options.ProbeInterval);
        Assert.Equal(TimeSpan.FromSeconds(10), options.WriteTimeout);
    }
}
