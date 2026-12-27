using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Tests.Transports;

/// <summary>The whole Win32 flag table of AC-19, without a spooler.</summary>
public class SpoolerStatusMapTests
{
    private const uint Paused = 0x1;
    private const uint Busy = 0x200;
    private const uint Processing = 0x4000;
    private const uint WarmingUp = 0x10000;
    private const uint TonerLow = 0x20000;
    private const uint UserIntervention = 0x100000;

    [Theory]
    [InlineData(0u, 0u, PrinterStatus.Online)]                        // ready / idle
    [InlineData(0x400u, 0u, PrinterStatus.Online)]                    // printing
    [InlineData(0u, 0x400u, PrinterStatus.Offline)]                   // work-offline attribute
    [InlineData(0x80u, 0u, PrinterStatus.Offline)]                    // offline status
    [InlineData(0x400u, 0x400u, PrinterStatus.Offline)]               // work-offline wins over printing
    [InlineData(0x10u, 0u, PrinterStatus.Error)]                      // paper out
    [InlineData(0x8u, 0u, PrinterStatus.Error)]                       // paper jam
    [InlineData(0x400000u, 0u, PrinterStatus.Error)]                  // door open
    [InlineData(0x2u, 0u, PrinterStatus.Error)]                       // error
    [InlineData(0x10u, 0x400u, PrinterStatus.Error)]                  // a fault wins over work-offline
    [InlineData(0x10u | 0x80u, 0u, PrinterStatus.Error)]              // a fault wins over offline
    [InlineData(0x10u | 0x400u, 0u, PrinterStatus.Error)]             // a fault wins over printing
    [InlineData(Paused, 0u, PrinterStatus.Unknown)]
    [InlineData(Busy, 0u, PrinterStatus.Unknown)]
    [InlineData(Processing, 0u, PrinterStatus.Unknown)]
    [InlineData(WarmingUp, 0u, PrinterStatus.Unknown)]
    [InlineData(TonerLow, 0u, PrinterStatus.Unknown)]
    [InlineData(UserIntervention, 0u, PrinterStatus.Unknown)]
    [InlineData(0x400u | Busy, 0u, PrinterStatus.Unknown)]            // printing plus something unmapped is not "idle or printing"
    [InlineData(0u, 0x1u, PrinterStatus.Online)]                      // other attribute bits (queued, direct, ...) do not matter
    public void The_status_and_attribute_words_map_to_one_status(uint status, uint attributes, string expected)
    {
        Assert.Equal(expected, SpoolerStatusMap.Map(status, attributes).Status);
    }

    [Theory]
    [InlineData(0x10u, "paper out")]
    [InlineData(0x8u, "paper jam")]
    [InlineData(0x400000u, "door open")]
    [InlineData(0x2u, "the printer driver reports an error")]
    public void An_error_state_says_what_is_wrong(uint status, string detail)
    {
        Assert.Equal(detail, SpoolerStatusMap.Map(status, 0).Detail);
    }

    [Fact]
    public void Online_offline_and_unknown_carry_no_error_text()
    {
        Assert.Null(SpoolerStatusMap.Map(0, 0).Detail);
        Assert.Null(SpoolerStatusMap.Map(0x80, 0).Detail);
        Assert.Null(SpoolerStatusMap.Map(Paused, 0).Detail);
    }

    [Fact]
    public void The_constants_match_the_win32_values()
    {
        Assert.Equal(0x2u, SpoolerStatusMap.Error);
        Assert.Equal(0x8u, SpoolerStatusMap.PaperJam);
        Assert.Equal(0x10u, SpoolerStatusMap.PaperOut);
        Assert.Equal(0x80u, SpoolerStatusMap.Offline);
        Assert.Equal(0x400u, SpoolerStatusMap.Printing);
        Assert.Equal(0x400000u, SpoolerStatusMap.DoorOpen);
        Assert.Equal(0x400u, SpoolerStatusMap.WorkOffline);
    }
}
