using System.Net;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.AspNetCore.Builder;
using Microsoft.AspNetCore.Hosting;
using Microsoft.AspNetCore.Mvc.Testing;
using Microsoft.AspNetCore.TestHost;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.DependencyInjection.Extensions;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

namespace FlexiPOS.PrintAgent.Tests;

/// <summary>
/// Hosts the agent in memory. TestServer has no socket, so each request is given the
/// remote address the test names, which is what the loopback guard looks at.
///
/// Every host gets its own data directory under the system temp path, deleted on dispose, so no
/// test writes to %ProgramData% (AC-46). Configure the host with <see cref="With"/>,
/// <see cref="UseDataDirectory"/> and <see cref="Configure"/> before the first request: the host
/// is built on first use and those calls throw afterwards.
/// </summary>
internal sealed class AgentFactory : WebApplicationFactory<Program>
{
    private readonly Dictionary<string, string> _settings = [];
    private readonly List<Action<IServiceCollection>> _serviceOverrides = [];
    private bool _ownsDataDirectory = true;
    private bool _hostBuilt;
    private bool _deliveryEnabled;

    public AgentFactory(IPAddress? remote, params string[] allowedOrigins)
    {
        RemoteAddress = remote;
        DataDirectory = new TempDirectory(create: false).FullPath;

        for (var i = 0; i < allowedOrigins.Length; i++)
        {
            _settings[$"PrintAgent:AllowedOrigins:{i}"] = allowedOrigins[i];
        }
    }

    /// <summary>The address the loopback guard sees. May be changed between requests.</summary>
    public IPAddress? RemoteAddress { get; set; }

    /// <summary>The directory this host keeps agent.db in.</summary>
    public string DataDirectory { get; private set; }

    /// <summary>
    /// The spooler every host uses unless a test replaces it. The real Windows spooler is never constructed by a
    /// test (AC-46).
    /// </summary>
    public FakeSpooler Spooler { get; } = new();

    /// <summary>
    /// The transports every host uses unless a test replaces them: no socket is ever opened to a printer (AC-46).
    /// </summary>
    public FakePrinterTransport Transports { get; } = new();

    /// <summary>The clock the host reads: the system clock unless <see cref="UseTimeProvider"/> replaced it.</summary>
    public TimeProvider Time { get; private set; } = TimeProvider.System;

    /// <summary>Every log entry the host wrote, captured at Trace.</summary>
    public CapturingLoggerProvider Logs { get; } = new();

    /// <summary>Sets a configuration value, e.g. <c>With("PrintAgent:MaxAttempts", "3")</c>.</summary>
    public AgentFactory With(string key, string value)
    {
        EnsureNotBuilt();
        _settings[key] = value;
        return this;
    }

    /// <summary>
    /// Points the host at an existing directory (for restart tests: a second host over the first
    /// one's files). The factory then does not delete it; its owner does.
    /// </summary>
    public AgentFactory UseDataDirectory(string path)
    {
        EnsureNotBuilt();
        DataDirectory = path;
        _ownsDataDirectory = false;
        return this;
    }

    /// <summary>
    /// Turns on the delivery lanes. Off by default: a test about submission, views or registration then sees its jobs
    /// stay exactly as submitted (queued) instead of racing a background worker. Delivery tests opt in.
    /// </summary>
    public AgentFactory WithDelivery()
    {
        EnsureNotBuilt();
        _deliveryEnabled = true;

        return this;
    }

    /// <summary>Replaces the clock every time-dependent part of the host reads.</summary>
    public AgentFactory UseTimeProvider(TimeProvider time)
    {
        Time = time;

        return Configure(services => services.AddSingleton(time));
    }

    /// <summary>Registers or replaces services after the application's own registrations.</summary>
    public AgentFactory Configure(Action<IServiceCollection> overrides)
    {
        EnsureNotBuilt();
        _serviceOverrides.Add(overrides);
        return this;
    }

    protected override void ConfigureWebHost(IWebHostBuilder builder)
    {
        _hostBuilt = true;

        builder.UseSetting("PrintAgent:DataDirectory", DataDirectory);

        foreach (var (key, value) in _settings)
        {
            builder.UseSetting(key, value);
        }

        builder.ConfigureLogging(logging =>
        {
            logging.AddProvider(Logs);
            // A provider-specific rule outranks the application's Logging:LogLevel:Default, so this
            // provider sees Trace whatever the shipped appsettings.json says.
            logging.AddFilter<CapturingLoggerProvider>(null, LogLevel.Trace);
        });

        builder.ConfigureServices(services => services.AddTransient<IStartupFilter>(_ => new RemoteAddressFilter(this)));

        builder.ConfigureTestServices(services =>
        {
            services.AddSingleton<ISpooler>(Spooler);
            services.AddSingleton<IPrinterTransportFactory>(Transports);

            if (!_deliveryEnabled)
            {
                services.RemoveAll<IJobNotifier>();
                services.AddSingleton<IJobNotifier, NoDeliveryNotifier>();

                foreach (var hosted in services.Where(d => d.ServiceType == typeof(IHostedService) && d.ImplementationType == typeof(SchedulerHost)).ToList())
                {
                    services.Remove(hosted);
                }
            }

            foreach (var overrides in _serviceOverrides)
            {
                overrides(services);
            }
        });
    }

    protected override void Dispose(bool disposing)
    {
        base.Dispose(disposing);

        if (disposing && _ownsDataDirectory)
        {
            TempDirectory.TryDelete(DataDirectory);
        }
    }

    public override async ValueTask DisposeAsync()
    {
        await base.DisposeAsync();

        if (_ownsDataDirectory)
        {
            TempDirectory.TryDelete(DataDirectory);
        }

        GC.SuppressFinalize(this);
    }

    private void EnsureNotBuilt()
    {
        if (_hostBuilt)
        {
            throw new InvalidOperationException("Configure the AgentFactory before its first request.");
        }
    }

    private sealed class RemoteAddressFilter(AgentFactory factory) : IStartupFilter
    {
        public Action<IApplicationBuilder> Configure(Action<IApplicationBuilder> next) => app =>
        {
            app.Use((context, pipeline) =>
            {
                context.Connection.RemoteIpAddress = factory.RemoteAddress;
                return pipeline();
            });
            next(app);
        };
    }

    private sealed class NoDeliveryNotifier : IJobNotifier
    {
        public void Notify(string printerId)
        {
        }
    }
}
