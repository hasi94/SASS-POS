using FlexiPOS.PrintAgent;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Printers;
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

app.UseAgentErrorEnvelope();
app.UseMiddleware<LoopbackOnlyMiddleware>();
app.UseCors();
app.UseRouting();
app.UseMiddleware<BearerTokenMiddleware>();

app.MapGet("/health", () => Results.Ok(new { status = "ok" })).AllowWithoutToken();

PairingEndpoints.Map(app);
PrinterEndpoints.Map(app);

app.Run();

return 0;

public partial class Program;
