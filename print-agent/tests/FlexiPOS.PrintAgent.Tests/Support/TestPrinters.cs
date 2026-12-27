using FlexiPOS.PrintAgent.Printers;

namespace FlexiPOS.PrintAgent.Tests.Support;

internal static class TestPrinters
{
    public static Printer Network(string address, string id = "p1", int charsPerLine = 42) => new(
        id, "Front counter", PrinterTypes.Receipt, PrinterConnections.Network, address, null, PrinterLanguages.EscPos,
        charsPerLine == 32 ? 58 : 80, charsPerLine, PrinterStatus.Unknown, null, null, 0, 0);

    public static Printer Spooler(string windowsName, string connection = PrinterConnections.OsDriver, string id = "p1") => new(
        id, "Receipt", PrinterTypes.Receipt, connection, windowsName, null, PrinterLanguages.EscPos,
        80, 42, PrinterStatus.Unknown, null, null, 0, 0);
}
