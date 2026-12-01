using System.Runtime.Versioning;
using System.Security.AccessControl;
using System.Security.Principal;

namespace FlexiPOS.PrintAgent.Storage;

/// <summary>The data directory cannot be used safely. The message is fit to show an operator.</summary>
internal sealed class DataDirectoryException(string message) : Exception(message);

/// <summary>
/// Creates the directory that holds <c>agent.db</c> and restricts who can read it (D-17, A-4). The
/// pairing commands open the database directly, so this ACL is the access control for them: only
/// SYSTEM, BUILTIN\Administrators and the identity the process runs as can open the file.
/// </summary>
internal static class DataDirectory
{
    private const string LocalSystemSid = "S-1-5-18";
    private const string AdministratorsSid = "S-1-5-32-544";

    /// <summary>
    /// Creates <paramref name="path"/> if needed and secures it. Returns the full path.
    /// <paramref name="allowedSidsForTesting"/> replaces the three Windows identities and exists only
    /// so the owner check can be exercised without elevation.
    /// </summary>
    public static string Prepare(string path, IReadOnlyCollection<string>? allowedSidsForTesting = null)
    {
        var full = Path.GetFullPath(path);
        var existed = Directory.Exists(full);

        if (OperatingSystem.IsWindows())
        {
            if (!existed)
            {
                Directory.CreateDirectory(full);
            }

            SecureWindows(full, existed, allowedSidsForTesting);
        }
        else
        {
            const UnixFileMode OwnerOnly = UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute;

            if (!existed)
            {
                Directory.CreateDirectory(full, OwnerOnly);
            }

            File.SetUnixFileMode(full, OwnerOnly);
        }

        return full;
    }

    [SupportedOSPlatform("windows")]
    private static void SecureWindows(string path, bool existed, IReadOnlyCollection<string>? allowedSidsForTesting)
    {
        var allowed = ResolveAllowedSids(allowedSidsForTesting);
        var directory = new DirectoryInfo(path);

        if (existed)
        {
            var owner = directory.GetAccessControl(AccessControlSections.Owner)
                .GetOwner(typeof(SecurityIdentifier)) as SecurityIdentifier;

            if (owner is null || !allowed.Contains(owner))
            {
                throw new DataDirectoryException(
                    $"The data directory '{path}' already exists and is owned by an account that is neither SYSTEM, "
                    + "an administrator nor the account the agent runs as. Refusing to use it: remove it, or take "
                    + "ownership of it as an administrator.");
            }
        }

        var security = new DirectorySecurity();
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);

        foreach (var sid in allowed)
        {
            security.AddAccessRule(new FileSystemAccessRule(
                sid,
                FileSystemRights.FullControl,
                InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit,
                PropagationFlags.None,
                AccessControlType.Allow));
        }

        directory.SetAccessControl(security);
    }

    [SupportedOSPlatform("windows")]
    private static HashSet<SecurityIdentifier> ResolveAllowedSids(IReadOnlyCollection<string>? overrideSids)
    {
        if (overrideSids is not null)
        {
            return overrideSids.Select(sid => new SecurityIdentifier(sid)).ToHashSet();
        }

        using var identity = WindowsIdentity.GetCurrent();
        var allowed = new HashSet<SecurityIdentifier>
        {
            new(LocalSystemSid),
            new(AdministratorsSid),
        };

        if (identity.User is not null)
        {
            allowed.Add(identity.User);
        }

        return allowed;
    }
}
