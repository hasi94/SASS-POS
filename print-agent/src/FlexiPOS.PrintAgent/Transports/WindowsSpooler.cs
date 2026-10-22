using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Runtime.Versioning;

namespace FlexiPOS.PrintAgent.Transports;

/// <summary>
/// The real Windows spooler through winspool.drv. No automated test constructs this class: a test machine has no
/// printer, and AC-46 forbids touching a real spooler. It is exercised by the hardware checklist (AC-42), and its
/// decision logic lives in <see cref="SpoolerStatusMap"/>, which is tested.
/// </summary>
[SupportedOSPlatform("windows")]
internal sealed class WindowsSpooler : ISpooler
{
    private const uint EnumLocal = 0x2;
    private const uint EnumConnections = 0x4;
    private const int ErrorInsufficientBuffer = 122;
    private const int ErrorInvalidPrinterName = 1801;

    public bool IsAvailable => true;

    public IReadOnlyList<SpoolerPrinter> Enumerate()
    {
        var defaultName = DefaultPrinterName();
        var buffer = IntPtr.Zero;

        try
        {
            const uint Level = 2;
            _ = NativeMethods.EnumPrinters(EnumLocal | EnumConnections, null, Level, IntPtr.Zero, 0, out var needed, out _);

            if (needed == 0)
            {
                return [];
            }

            buffer = Marshal.AllocHGlobal((int)needed);

            if (!NativeMethods.EnumPrinters(EnumLocal | EnumConnections, null, Level, buffer, needed, out _, out var count))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            var size = Marshal.SizeOf<PrinterInfo2>();
            var printers = new List<SpoolerPrinter>((int)count);

            for (var i = 0; i < count; i++)
            {
                var info = Marshal.PtrToStructure<PrinterInfo2>(buffer + (i * size));
                var name = Marshal.PtrToStringUni(info.PrinterName) ?? string.Empty;

                if (name.Length == 0)
                {
                    continue;
                }

                printers.Add(new SpoolerPrinter(
                    name,
                    string.Equals(name, defaultName, StringComparison.OrdinalIgnoreCase),
                    Marshal.PtrToStringUni(info.DriverName) ?? string.Empty));
            }

            return printers;
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }

    public SpoolerPrinterState? GetState(string printerName)
    {
        if (!NativeMethods.OpenPrinter(printerName, out var handle, IntPtr.Zero))
        {
            var error = Marshal.GetLastWin32Error();

            return error == ErrorInvalidPrinterName ? null : throw new Win32Exception(error);
        }

        var buffer = IntPtr.Zero;

        try
        {
            const uint Level = 2;
            _ = NativeMethods.GetPrinter(handle, Level, IntPtr.Zero, 0, out var needed);

            if (Marshal.GetLastWin32Error() != ErrorInsufficientBuffer || needed == 0)
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            buffer = Marshal.AllocHGlobal((int)needed);

            if (!NativeMethods.GetPrinter(handle, Level, buffer, needed, out _))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            var info = Marshal.PtrToStructure<PrinterInfo2>(buffer);

            return SpoolerStatusMap.Map(info.Status, info.Attributes);
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
            NativeMethods.ClosePrinter(handle);
        }
    }

    public void WriteRaw(string printerName, string documentName, byte[] data)
    {
        if (!NativeMethods.OpenPrinter(printerName, out var handle, IntPtr.Zero))
        {
            throw new Win32Exception(Marshal.GetLastWin32Error());
        }

        var documentStarted = false;
        var pageStarted = false;

        try
        {
            var document = new DocInfo1 { DocName = documentName, OutputFile = null, DataType = "RAW" };

            if (NativeMethods.StartDocPrinter(handle, 1, ref document) == 0)
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            documentStarted = true;

            if (!NativeMethods.StartPagePrinter(handle))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            pageStarted = true;

            var offset = 0;

            while (offset < data.Length)
            {
                var chunk = data.AsSpan(offset);

                if (!NativeMethods.WritePrinter(handle, ref MemoryMarshal.GetReference(chunk), chunk.Length, out var written))
                {
                    throw new Win32Exception(Marshal.GetLastWin32Error());
                }

                if (written <= 0)
                {
                    throw new Win32Exception("The spooler accepted no bytes.");
                }

                offset += written;
            }

            if (!NativeMethods.EndPagePrinter(handle))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            pageStarted = false;

            if (!NativeMethods.EndDocPrinter(handle))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            documentStarted = false;
        }
        finally
        {
            // Close whatever is still open so a failed write does not leave a half-spooled document behind.
            if (pageStarted)
            {
                NativeMethods.EndPagePrinter(handle);
            }

            if (documentStarted)
            {
                NativeMethods.EndDocPrinter(handle);
            }

            NativeMethods.ClosePrinter(handle);
        }
    }

    private static string? DefaultPrinterName()
    {
        var length = 0;
        _ = NativeMethods.GetDefaultPrinter(null, ref length);

        if (length <= 0)
        {
            return null;
        }

        var name = new System.Text.StringBuilder(length);

        return NativeMethods.GetDefaultPrinter(name, ref length) ? name.ToString() : null;
    }

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    private struct PrinterInfo2
    {
        public IntPtr ServerName;
        public IntPtr PrinterName;
        public IntPtr ShareName;
        public IntPtr PortName;
        public IntPtr DriverName;
        public IntPtr Comment;
        public IntPtr Location;
        public IntPtr DevMode;
        public IntPtr SepFile;
        public IntPtr PrintProcessor;
        public IntPtr Datatype;
        public IntPtr Parameters;
        public IntPtr SecurityDescriptor;
        public uint Attributes;
        public uint Priority;
        public uint DefaultPriority;
        public uint StartTime;
        public uint UntilTime;
        public uint Status;
        public uint Jobs;
        public uint AveragePpm;
    }

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    private struct DocInfo1
    {
        [MarshalAs(UnmanagedType.LPWStr)]
        public string DocName;

        [MarshalAs(UnmanagedType.LPWStr)]
        public string? OutputFile;

        [MarshalAs(UnmanagedType.LPWStr)]
        public string DataType;
    }

    private static class NativeMethods
    {
        private const string Library = "winspool.drv";

        [DllImport(Library, EntryPoint = "EnumPrintersW", SetLastError = true, CharSet = CharSet.Unicode)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool EnumPrinters(uint flags, string? name, uint level, IntPtr printerEnum, uint bufferSize, out uint needed, out uint returned);

        [DllImport(Library, EntryPoint = "GetDefaultPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool GetDefaultPrinter(System.Text.StringBuilder? buffer, ref int size);

        [DllImport(Library, EntryPoint = "OpenPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool OpenPrinter(string printerName, out IntPtr handle, IntPtr defaults);

        [DllImport(Library, EntryPoint = "ClosePrinter", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool ClosePrinter(IntPtr handle);

        [DllImport(Library, EntryPoint = "GetPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool GetPrinter(IntPtr handle, uint level, IntPtr buffer, uint bufferSize, out uint needed);

        [DllImport(Library, EntryPoint = "StartDocPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        public static extern int StartDocPrinter(IntPtr handle, int level, ref DocInfo1 document);

        [DllImport(Library, EntryPoint = "EndDocPrinter", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool EndDocPrinter(IntPtr handle);

        [DllImport(Library, EntryPoint = "StartPagePrinter", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool StartPagePrinter(IntPtr handle);

        [DllImport(Library, EntryPoint = "EndPagePrinter", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool EndPagePrinter(IntPtr handle);

        [DllImport(Library, EntryPoint = "WritePrinter", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool WritePrinter(IntPtr handle, ref byte buffer, int count, out int written);
    }
}
