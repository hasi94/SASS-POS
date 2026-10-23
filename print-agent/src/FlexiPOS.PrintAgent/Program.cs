using FlexiPOS.PrintAgent;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Transports;

// A first argument that is a word, not an option, is a local verb (pair-code, unpair): run it and exit
// without building the web host.
if (AdminCli.IsCommand(args))
{
    return AdminCli.RunMain(args, Console.Out, Console.Error, TimeProvider.System);
}

var builder = WebApplication.CreateBuilder(args);

builder.Host.UseWindowsService(options => options.ServiceName = "FlexiPOS Print Agent");

var options = builder.Configuration.GetSection(PrintAgentOptions.Section).Get<PrintAgentOptions>()
    ?? new PrintAgentOptions();

builder.Services.AddSingleton(options);

builder.Services.AddSingleton(_ =>
{
    var database = new AgentDatabase(DataDirectory.Prepare(options.EffectiveDataDirectory));
    database.EnsureSchema();

    return database;
});

builder.Services.AddSingleton(TimeProvider.System);
builder.Services.AddSingleton<PairingStore>();
builder.Services.AddSingleton<PairingService>();
// PairingCodeIssuer is deliberately not registered: only the local command may mint codes (D-3, D-28).

builder.Services.AddSingleton<IPrinterAddressPolicy, PrivateNetworkAddressPolicy>();
builder.Services.AddSingleton<IHostResolver, SystemHostResolver>();
builder.Services.AddSingleton<ISpooler>(_ => SpoolerFactory.Create());
builder.Services.AddSingleton<IPrinterConnector, TcpPrinterConnector>();
builder.Services.AddSingleton<NetworkTransport>();
builder.Services.AddSingleton<SpoolerTransport>();
builder.Services.AddSingleton<IPrinterTransportFactory, PrinterTransportFactory>();
builder.Services.AddSingleton<PrinterStore>();
builder.Services.AddSingleton<PrinterValidator>();
builder.Services.AddSingleton(services => InstanceLock.Acquire(services.GetRequiredService<AgentDatabase>().DataDirectory));
builder.Services.AddSingleton(services =>
{
    // The instance lock is taken first, and recovery runs here, once, before any lane can read a job (A-5, A-6). The
    // local commands never come through this factory.
    _ = services.GetRequiredService<InstanceLock>();
    var store = new JobStore(
        services.GetRequiredService<AgentDatabase>(), services.GetRequiredService<TimeProvider>(), services.GetRequiredService<PrintAgentOptions>());
    store.RecoverInterrupted();

    return store;
});
builder.Services.AddSingleton<PrintScheduler>();
builder.Services.AddSingleton<IJobNotifier>(services => services.GetRequiredService<PrintScheduler>());
builder.Services.AddHostedService<SchedulerHost>();
builder.Services.AddSingleton<RetentionService>();
builder.Services.AddHostedService(services => services.GetRequiredService<RetentionService>());
builder.Services.AddSingleton<PrinterGate>();
builder.Services.AddSingleton<PrinterHealthService>();
builder.Services.AddSingleton<ProbeService>();
builder.Services.AddHostedService(services => services.GetRequiredService<ProbeService>());

builder.Services.ConfigureHttpJsonOptions(json => AgentJson.Apply(json.SerializerOptions));

builder.WebHost.ConfigureKestrel(kestrel => KestrelBinding.Configure(kestrel, options));

builder.Services.AddCors(cors => cors.AddDefaultPolicy(policy =>
{
    if (options.AllowedOrigins.Length > 0)
    {
        policy.WithOrigins(options.AllowedOrigins).AllowAnyHeader().AllowAnyMethod();
    }
}));

var app = builder.Build();

// Fail at start-up, with the operator-facing message, rather than on the first request.
app.Services.GetRequiredService<AgentDatabase>();
app.Services.GetRequiredService<JobStore>();

app.UseAgentErrorEnvelope();
app.UseMiddleware<LoopbackOnlyMiddleware>();
app.UseCors();
app.UseRouting();
app.UseMiddleware<BearerTokenMiddleware>();

app.MapGet("/health", () => Results.Ok(new { status = "ok" })).AllowWithoutToken();

PairingEndpoints.Map(app);
PrinterEndpoints.Map(app);
StatusEndpoint.Map(app);
JobEndpoints.Map(app);

app.Run();

return 0;

public partial class Program;
