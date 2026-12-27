using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Storage;

public class InstanceLockTests
{
    [Fact]
    public void A_second_lock_on_the_same_directory_is_refused()
    {
        using var temp = new TempDirectory();
        using var first = InstanceLock.Acquire(temp.FullPath);

        Assert.Throws<InstanceAlreadyRunningException>(() => InstanceLock.Acquire(temp.FullPath));
    }

    [Fact]
    public void The_lock_can_be_taken_again_once_the_first_holder_lets_go()
    {
        using var temp = new TempDirectory();

        InstanceLock.Acquire(temp.FullPath).Dispose();

        using var again = InstanceLock.Acquire(temp.FullPath);
    }

    [Fact]
    public void Different_directories_do_not_share_a_lock()
    {
        using var one = new TempDirectory();
        using var two = new TempDirectory();
        using var first = InstanceLock.Acquire(one.FullPath);

        using var second = InstanceLock.Acquire(two.FullPath);
    }

    [Fact]
    public void A_missing_directory_is_reported_as_itself_not_as_another_instance()
    {
        using var temp = new TempDirectory();

        Assert.ThrowsAny<IOException>(() => InstanceLock.Acquire(Path.Combine(temp.FullPath, "missing")));
    }
}
