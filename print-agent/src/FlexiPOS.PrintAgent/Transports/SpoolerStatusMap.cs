using FlexiPOS.PrintAgent.Printers;

namespace FlexiPOS.PrintAgent.Transports;

/// <summary>
/// Turns the Win32 <c>PRINTER_INFO_2.Status</c> and <c>Attributes</c> words into one of the agent's four statuses
/// (AC-19). Pure, so the whole table is tested without a spooler. Honest about its limit: a USB receipt printer
/// often reports "ready" whatever the device is doing, because the spooler only knows what the driver tells it.
/// </summary>
internal static class SpoolerStatusMap
{
    // PRINTER_STATUS_*
    public const uint Error = 0x2;
    public const uint PaperJam = 0x8;
    public const uint PaperOut = 0x10;
    public const uint Offline = 0x80;
    public const uint Printing = 0x400;
    public const uint DoorOpen = 0x400000;

    // PRINTER_ATTRIBUTE_*
    public const uint WorkOffline = 0x400;

    /// <summary>
    /// A fault flag wins, then offline (the work-offline attribute or the offline status), then an idle or
    /// printing printer is online. Anything else (paused, busy, warming up, toner low, ...) is not mapped and stays
    /// <c>unknown</c> rather than guessing.
    /// </summary>
    public static SpoolerPrinterState Map(uint status, uint attributes)
    {
        if ((status & PaperOut) != 0)
        {
            return new SpoolerPrinterState(PrinterStatus.Error, "paper out");
        }

        if ((status & PaperJam) != 0)
        {
            return new SpoolerPrinterState(PrinterStatus.Error, "paper jam");
        }

        if ((status & DoorOpen) != 0)
        {
            return new SpoolerPrinterState(PrinterStatus.Error, "door open");
        }

        if ((status & Error) != 0)
        {
            return new SpoolerPrinterState(PrinterStatus.Error, "the printer driver reports an error");
        }

        if ((attributes & WorkOffline) != 0 || (status & Offline) != 0)
        {
            return new SpoolerPrinterState(PrinterStatus.Offline);
        }

        // Idle (0) or printing (and nothing else) is online.
        return (status & ~Printing) == 0
            ? new SpoolerPrinterState(PrinterStatus.Online)
            : new SpoolerPrinterState(PrinterStatus.Unknown);
    }
}
