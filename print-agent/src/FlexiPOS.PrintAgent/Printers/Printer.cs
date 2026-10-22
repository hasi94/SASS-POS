namespace FlexiPOS.PrintAgent.Printers;

/// <summary>The values of <c>printers.type</c> this agent can drive. <c>label</c> and <c>a4</c> are known but not supported.</summary>
internal static class PrinterTypes
{
    public const string Receipt = "receipt";
    public const string Kitchen = "kitchen";
    public const string Bar = "bar";

    public static readonly string[] Supported = [Receipt, Kitchen, Bar];
    public static readonly string[] NotSupported = ["label", "a4"];
}

internal static class PrinterConnections
{
    public const string Network = "network";
    public const string Usb = "usb";
    public const string OsDriver = "os_driver";

    public static readonly string[] Supported = [Network, Usb, OsDriver];
    public static readonly string[] NotSupported = ["bluetooth"];

    /// <summary><c>usb</c> and <c>os_driver</c> both print through the Windows spooler (D-10).</summary>
    public static bool IsSpooler(string connection) => connection is Usb or OsDriver;
}

internal static class PrinterLanguages
{
    public const string EscPos = "escpos";

    public static readonly string[] Supported = [EscPos];
    public static readonly string[] NotSupported = ["zpl", "pdf"];
}

/// <summary>The values of <c>printers.status</c> (database.md section 6.17).</summary>
internal static class PrinterStatus
{
    public const string Unknown = "unknown";
    public const string Online = "online";
    public const string Offline = "offline";
    public const string Error = "error";
}

/// <summary>A registered printer as stored. Times are Unix milliseconds.</summary>
internal sealed record Printer(
    string Id,
    string Name,
    string Type,
    string Connection,
    string Address,
    string? Model,
    string Language,
    int PaperWidthMm,
    int CharsPerLine,
    string Status,
    long? LastSeenAt,
    string? LastError,
    long CreatedAt,
    long UpdatedAt);

/// <summary>The validated, defaulted fields of a <c>PUT /v1/printers/{printerId}</c> body.</summary>
internal sealed record PrinterInput(
    string Name,
    string Type,
    string Connection,
    string Address,
    string? Model,
    string Language,
    int PaperWidthMm,
    int CharsPerLine);
