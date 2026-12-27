using System.Collections.Concurrent;

namespace FlexiPOS.PrintAgent.Printers;

/// <summary>
/// One <see cref="SemaphoreSlim"/> per printer id. A lane holds its printer's gate for the whole of a delivery;
/// a background or refresh probe tries the gate with no wait and skips the printer if it is taken. Many network
/// ESC/POS printers accept one TCP connection at a time, so a probe opened beside a delivery would report a false
/// <c>offline</c> (D-27).
/// </summary>
internal sealed class PrinterGate
{
    private readonly ConcurrentDictionary<string, SemaphoreSlim> _gates = new(StringComparer.Ordinal);

    public SemaphoreSlim For(string printerId) => _gates.GetOrAdd(printerId, _ => new SemaphoreSlim(1, 1));
}
