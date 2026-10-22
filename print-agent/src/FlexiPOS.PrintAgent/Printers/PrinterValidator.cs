using System.Net;
using System.Text.Json;
using FlexiPOS.PrintAgent.Http;

namespace FlexiPOS.PrintAgent.Printers;

/// <summary>
/// Validates the body of <c>PUT /v1/printers/{printerId}</c> against the contract's field table and returns every
/// problem with its path (AC-16). The address policy is applied here to IPv4 literals and to the name
/// <c>localhost</c>; any other hostname is checked when the agent connects, against every address it resolves to.
/// </summary>
internal sealed class PrinterValidator(IPrinterAddressPolicy policy)
{
    public const int MaxNameLength = 100;
    public const int MaxModelLength = 100;
    public const int MaxSpoolerNameLength = 255;
    public const int DefaultCharsPerLine80 = 42;
    public const int DefaultCharsPerLine58 = 32;

    public PrinterInput? Validate(JsonElement body, List<ValidationError> errors)
    {
        var before = errors.Count;
        var fields = FieldReader.ForObject(body, "$", errors);

        if (fields is null)
        {
            return null;
        }

        var name = fields.ReadString("name", required: true, MaxNameLength);
        var type = fields.ReadChoice("type", required: true, PrinterTypes.Supported, PrinterTypes.NotSupported);
        var connection = fields.ReadChoice("connection", required: true, PrinterConnections.Supported, PrinterConnections.NotSupported);
        var addressText = fields.ReadString("address", required: true, int.MaxValue);
        var model = fields.ReadString("model", required: false, MaxModelLength);
        var language = fields.ReadChoice("language", required: false, PrinterLanguages.Supported, PrinterLanguages.NotSupported)
            ?? PrinterLanguages.EscPos;
        var paperWidth = ReadPaperWidth(fields);
        var charsPerLine = fields.ReadInt("chars_per_line", required: false, min: 20, max: 80);
        fields.RejectUnknown();

        string? address = null;

        if (connection is not null && addressText is not null)
        {
            address = ValidateAddress(connection, addressText, fields.PathOf("address"), errors);
        }

        if (errors.Count > before || name is null || type is null || connection is null || address is null)
        {
            return null;
        }

        var width = paperWidth ?? 80;

        return new PrinterInput(
            name,
            type,
            connection,
            address,
            model,
            language,
            width,
            charsPerLine ?? (width == 58 ? DefaultCharsPerLine58 : DefaultCharsPerLine80));
    }

    private static int? ReadPaperWidth(FieldReader fields)
    {
        var width = fields.ReadInt("paper_width_mm", required: false, int.MinValue, int.MaxValue);

        if (width is not (null or 58 or 80))
        {
            fields.Fail(ValidationError.Invalid(fields.PathOf("paper_width_mm"), "Must be 58 or 80."));

            return null;
        }

        return width;
    }

    private string? ValidateAddress(string connection, string text, string path, List<ValidationError> errors)
    {
        if (PrinterConnections.IsSpooler(connection))
        {
            if (text.Length > MaxSpoolerNameLength)
            {
                errors.Add(ValidationError.TooLong(path, $"Must be at most {MaxSpoolerNameLength} characters."));

                return null;
            }

            // A name that is not installed right now is fine: the printer may simply be unplugged.
            return text;
        }

        if (!PrinterAddress.TryParse(text, out var address, out var problem))
        {
            errors.Add(problem switch
            {
                AddressProblem.Required => ValidationError.Required(path),
                AddressProblem.PortOutOfRange => ValidationError.OutOfRange(path, "The port must be between 1 and 65535."),
                AddressProblem.Ipv6 => ValidationError.AddressNotAllowed(path, "IPv6 printer addresses are not accepted."),
                _ => ValidationError.Invalid(path, "Must be a host or host:port."),
            });

            return null;
        }

        var checkedAddress = address!.Literal
            ?? (string.Equals(address.Host, "localhost", StringComparison.Ordinal) ? IPAddress.Loopback : null);

        if (checkedAddress is not null && !policy.IsAllowed(checkedAddress))
        {
            errors.Add(ValidationError.AddressNotAllowed(
                path, "The address must be on the local network: 10.x.x.x, 172.16-31.x.x or 192.168.x.x."));

            return null;
        }

        return address.Normalised;
    }
}
