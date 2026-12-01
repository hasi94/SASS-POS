using System.Runtime.Versioning;
using System.Security.AccessControl;
using System.Security.Principal;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Storage;

public class DataDirectoryTests
{
    [Fact]
    public void A_missing_directory_is_created_including_its_parents()
    {
        using var temp = new TempDirectory();
        var target = Path.Combine(temp.FullPath, "a", "b", "agent");

        var prepared = DataDirectory.Prepare(target);

        Assert.Equal(Path.GetFullPath(target), prepared);
        Assert.True(Directory.Exists(target));
    }

    [Fact]
    public void Preparing_twice_is_harmless_and_keeps_existing_files()
    {
        using var temp = new TempDirectory();
        var target = Path.Combine(temp.FullPath, "agent");
        DataDirectory.Prepare(target);
        File.WriteAllText(Path.Combine(target, "keep.txt"), "x");

        DataDirectory.Prepare(target);

        Assert.True(File.Exists(Path.Combine(target, "keep.txt")));
    }

    [WindowsFact]
    [SupportedOSPlatform("windows")]
    public void On_Windows_only_system_administrators_and_the_current_account_have_access_and_inheritance_is_off()
    {
        using var temp = new TempDirectory();
        var target = DataDirectory.Prepare(Path.Combine(temp.FullPath, "agent"));

        var security = new DirectoryInfo(target).GetAccessControl();
        using var identity = WindowsIdentity.GetCurrent();
        var expected = new HashSet<string> { "S-1-5-18", "S-1-5-32-544", identity.User!.Value };

        Assert.True(security.AreAccessRulesProtected, "inherited rules from the parent must not apply");

        var rules = security.GetAccessRules(includeExplicit: true, includeInherited: true, typeof(SecurityIdentifier))
            .Cast<FileSystemAccessRule>()
            .ToList();

        Assert.Equal(expected, rules.Select(rule => rule.IdentityReference.Value).ToHashSet());
        Assert.All(rules, rule =>
        {
            Assert.Equal(AccessControlType.Allow, rule.AccessControlType);
            Assert.Equal(FileSystemRights.FullControl, rule.FileSystemRights);
            Assert.False(rule.IsInherited);
            Assert.Equal(InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit, rule.InheritanceFlags);
        });
    }

    [WindowsFact]
    [SupportedOSPlatform("windows")]
    public void On_Windows_a_file_created_inside_inherits_the_restriction()
    {
        using var temp = new TempDirectory();
        var target = DataDirectory.Prepare(Path.Combine(temp.FullPath, "agent"));
        var file = Path.Combine(target, "agent.db");
        File.WriteAllText(file, "x");

        var rules = new FileInfo(file).GetAccessControl()
            .GetAccessRules(true, true, typeof(SecurityIdentifier))
            .Cast<FileSystemAccessRule>()
            .Select(rule => rule.IdentityReference.Value)
            .ToHashSet();

        Assert.False(rules.Contains("S-1-5-32-545"), "BUILTIN\\Users must not be able to read the database");
        Assert.False(rules.Contains("S-1-1-0"), "Everyone must not be able to read the database");
        Assert.Contains("S-1-5-18", rules);
    }

    [WindowsFact]
    [SupportedOSPlatform("windows")]
    public void On_Windows_an_existing_directory_whose_owner_is_not_trusted_is_refused()
    {
        using var temp = new TempDirectory();
        var target = Path.Combine(temp.FullPath, "agent");
        Directory.CreateDirectory(target);

        // Trust only SYSTEM: whoever created this directory (this account, or Administrators when
        // elevated) is then an untrusted owner.
        var exception = Assert.Throws<DataDirectoryException>(() => DataDirectory.Prepare(target, ["S-1-5-18"]));

        Assert.Contains("owned by an account", exception.Message);
    }

    [WindowsFact]
    [SupportedOSPlatform("windows")]
    public void On_Windows_the_owner_check_is_what_refuses_and_a_freshly_created_directory_is_exempt()
    {
        // The control for the test above: the same restricted trust list does not refuse a directory
        // the agent creates itself, so the refusal above comes from the owner check and nothing else.
        using var temp = new TempDirectory();
        var target = Path.Combine(temp.FullPath, "fresh");

        var prepared = DataDirectory.Prepare(target, ["S-1-5-18"]);

        Assert.True(Directory.Exists(prepared));
    }

    [NonWindowsFact]
    [UnsupportedOSPlatform("windows")]
    public void Off_Windows_the_directory_is_readable_by_its_owner_only()
    {
        using var temp = new TempDirectory();
        var target = DataDirectory.Prepare(Path.Combine(temp.FullPath, "agent"));

        Assert.Equal(
            UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute,
            File.GetUnixFileMode(target));
    }
}
