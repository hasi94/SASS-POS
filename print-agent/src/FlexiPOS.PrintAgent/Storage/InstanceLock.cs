namespace FlexiPOS.PrintAgent.Storage;

/// <summary>Another agent already holds the data directory.</summary>
internal sealed class InstanceAlreadyRunningException(string directory)
    : Exception($"Another print agent is already using '{directory}'.");

/// <summary>
/// Holds <c>agent.lock</c> open with no sharing for the life of the service (A-5). Start-up recovery
/// re-queues jobs that were <c>sent</c>; a second instance on the same directory must not do that to a
/// job the first one is printing, so the second instance refuses to start. The local commands do not
/// take this lock: they only write the pairing row.
/// </summary>
internal sealed class InstanceLock : IDisposable
{
    public const string FileName = "agent.lock";

    private readonly FileStream _handle;

    private InstanceLock(FileStream handle)
    {
        _handle = handle;
    }

    public static InstanceLock Acquire(string dataDirectory)
    {
        try
        {
            var handle = new FileStream(
                Path.Combine(dataDirectory, FileName),
                FileMode.OpenOrCreate,
                FileAccess.ReadWrite,
                FileShare.None);

            return new InstanceLock(handle);
        }
        catch (IOException exception) when (exception.GetType() == typeof(IOException))
        {
            // A sharing violation is a plain IOException; a missing directory or a full disk is a subclass
            // or another type and must surface as itself rather than as "another agent is running".
            throw new InstanceAlreadyRunningException(dataDirectory);
        }
    }

    public void Dispose() => _handle.Dispose();
}
