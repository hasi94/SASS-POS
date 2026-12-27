using System.Net;
using System.Net.Http.Json;
using System.Runtime.Versioning;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text.Json;
using System.Text.RegularExpressions;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Pairing;

public partial class AdminCliTests
{
    private sealed class Run(int exitCode, string stdout, string stderr)
    {
        public int ExitCode { get; } = exitCode;
        public string Stdout { get; } = stdout;
        public string Stderr { get; } = stderr;

        /// <summary>The eight digits printed as 1234-5678, or null if no code was printed.</summary>
        public string? Code => CodePattern().Match(Stdout) is { Success: true } match ? match.Groups[1].Value + match.Groups[2].Value : null;
    }

    [GeneratedRegex(@"\b(\d{4})-(\d{4})\b")]
    private static partial Regex CodePattern();

    private static Run Cli(string directory, params string[] args)
    {
        using var stdout = new StringWriter();
        using var stderr = new StringWriter();
        var options = new PrintAgentOptions { DataDirectory = directory };

        var exit = AdminCli.Run(args, options, stdout, stderr, TimeProvider.System);

        return new Run(exit, stdout.ToString(), stderr.ToString());
    }

    [Fact]
    public void The_pair_code_verb_prints_an_eight_digit_code_with_its_lifetime_and_exits_zero()
    {
        using var temp = new TempDirectory(create: false);

        var run = Cli(temp.FullPath, "pair-code");

        Assert.Equal(0, run.ExitCode);
        Assert.NotNull(run.Code);
        Assert.Matches(@"Pairing code: \d{4}-\d{4}", run.Stdout);
        Assert.Contains("10 minutes", run.Stdout);
        Assert.Contains("one use", run.Stdout);
        Assert.Contains("earlier unused code", run.Stdout);
        Assert.Equal(string.Empty, run.Stderr);
    }

    [Fact]
    public void The_pair_code_verb_creates_the_data_directory_and_database_when_nothing_has_run_yet()
    {
        using var temp = new TempDirectory(create: false);

        Cli(temp.FullPath, "pair-code");

        Assert.True(File.Exists(Path.Combine(temp.FullPath, AgentDatabase.FileName)));
    }

    [Fact]
    public void The_code_is_stored_only_as_a_hash()
    {
        using var temp = new TempDirectory(create: false);

        var run = Cli(temp.FullPath, "pair-code");
        var row = new PairingStore(new AgentDatabase(temp.FullPath)).Read();

        Assert.Equal(32, row.CodeHash!.Length);
        Assert.DoesNotContain(run.Code!, Convert.ToHexString(row.CodeHash));
        Assert.Equal(CodeStates.Active, row.CodeState);
    }

    [Fact]
    public async Task A_code_printed_against_a_running_hosts_directory_pairs_that_host_over_http()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();   // the host is running; the verb runs beside it

        var run = Cli(factory.DataDirectory, "pair-code");
        var response = await client.PostAsJsonAsync("/v1/pair", new { code = run.Code });

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.True((await client.GetFromJsonAsync<JsonElement>("/v1/info")).GetProperty("paired").GetBoolean());
    }

    [Fact]
    public async Task The_displayed_form_with_its_hyphen_is_accepted_by_the_host()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();
        var run = Cli(factory.DataDirectory, "pair-code");
        var displayed = CodePattern().Match(run.Stdout).Value;

        var response = await client.PostAsJsonAsync("/v1/pair", new { code = displayed });

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
    }

    [Fact]
    public async Task Running_the_verb_again_voids_the_earlier_code()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();
        var first = Cli(factory.DataDirectory, "pair-code");
        var second = Cli(factory.DataDirectory, "pair-code");

        var withFirst = await client.PostAsJsonAsync("/v1/pair", new { code = first.Code });
        var withSecond = await client.PostAsJsonAsync("/v1/pair", new { code = second.Code });

        Assert.NotEqual(first.Code, second.Code);
        Assert.Equal(HttpStatusCode.Unauthorized, withFirst.StatusCode);
        Assert.Equal(HttpStatusCode.OK, withSecond.StatusCode);
    }

    [Fact]
    public async Task The_code_never_reaches_the_hosts_log_or_the_cli_error_stream()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();
        var run = Cli(factory.DataDirectory, "pair-code");
        await client.PostAsJsonAsync("/v1/pair", new { code = run.Code });

        Assert.DoesNotContain(factory.Logs.Entries, entry => entry.AllText.Contains(run.Code!) || entry.AllText.Contains(run.Code!.Insert(4, "-")));
        Assert.DoesNotContain(run.Code!, run.Stderr);
    }

    [Fact]
    public async Task The_unpair_verb_revokes_the_token_and_the_agent_reports_paired_false()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var session = await Paired.PairAsync(factory);
        var before = await session.Client.GetAsync("/no/such/route");

        var run = Cli(factory.DataDirectory, "unpair");
        var after = await session.Client.GetAsync("/no/such/route");
        var info = await factory.CreateClient().GetFromJsonAsync<JsonElement>("/v1/info");

        Assert.Equal(HttpStatusCode.NotFound, before.StatusCode);   // authenticated, no such route
        Assert.Equal(0, run.ExitCode);
        Assert.Contains("Unpaired", run.Stdout);
        Assert.Equal(HttpStatusCode.Unauthorized, after.StatusCode);
        Assert.False(info.GetProperty("paired").GetBoolean());
    }

    [Fact]
    public async Task The_unpair_verb_also_voids_a_code_that_was_not_used()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();
        var unused = Cli(factory.DataDirectory, "pair-code");

        Cli(factory.DataDirectory, "unpair");
        var response = await client.PostAsJsonAsync("/v1/pair", new { code = unused.Code });

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
    }

    [Fact]
    public void Unpairing_when_nobody_is_paired_is_not_an_error()
    {
        using var temp = new TempDirectory(create: false);

        var run = Cli(temp.FullPath, "unpair");

        Assert.Equal(0, run.ExitCode);
        Assert.Contains("No browser was paired", run.Stdout);
    }

    [Theory]
    [InlineData("frobnicate")]
    [InlineData("PAIR-CODE")]
    [InlineData("")]
    public void An_unknown_verb_prints_usage_to_the_error_stream_exits_2_and_touches_nothing(string verb)
    {
        using var temp = new TempDirectory(create: false);

        var run = Cli(temp.FullPath, verb);

        Assert.Equal(2, run.ExitCode);
        Assert.Contains("Usage", run.Stderr);
        Assert.Contains("pair-code", run.Stderr);
        Assert.Contains("unpair", run.Stderr);
        Assert.Equal(string.Empty, run.Stdout);
        Assert.False(Directory.Exists(temp.FullPath), "a rejected verb must not create the data directory");
    }

    [Fact]
    public void No_verb_at_all_is_a_usage_error()
    {
        using var temp = new TempDirectory(create: false);

        Assert.Equal(2, Cli(temp.FullPath).ExitCode);
    }

    [Fact]
    public void A_data_directory_that_cannot_be_created_exits_1_without_printing_a_code()
    {
        using var temp = new TempDirectory();
        var blocker = Path.Combine(temp.FullPath, "a-file");
        File.WriteAllText(blocker, "not a directory");

        var run = Cli(Path.Combine(blocker, "agent"), "pair-code");

        Assert.Equal(1, run.ExitCode);
        Assert.Null(run.Code);
        Assert.NotEqual(string.Empty, run.Stderr);
    }

    [WindowsFact]
    [SupportedOSPlatform("windows")]
    public void When_the_account_may_not_create_the_data_directory_the_verb_asks_for_an_elevated_prompt_and_exits_1()
    {
        using var parent = new TempDirectory();
        var directory = new DirectoryInfo(parent.FullPath);
        var me = WindowsIdentity.GetCurrent().User!;
        var deny = new FileSystemAccessRule(
            me, FileSystemRights.CreateDirectories | FileSystemRights.CreateFiles,
            InheritanceFlags.None, PropagationFlags.None, AccessControlType.Deny);
        var security = directory.GetAccessControl();
        security.AddAccessRule(deny);
        directory.SetAccessControl(security);

        try
        {
            var run = Cli(Path.Combine(parent.FullPath, "agent"), "pair-code");

            Assert.Equal(1, run.ExitCode);
            Assert.Contains("elevated", run.Stderr);
            Assert.Null(run.Code);
            Assert.Equal(string.Empty, run.Stdout);
        }
        finally
        {
            var restore = directory.GetAccessControl();
            restore.RemoveAccessRule(deny);
            directory.SetAccessControl(restore);
        }
    }

    [WindowsFact]
    public void When_the_database_file_cannot_be_opened_the_verb_asks_for_an_elevated_prompt_and_exits_1()
    {
        using var temp = new TempDirectory(create: false);
        Cli(temp.FullPath, "pair-code");   // creates the database

        // Another account holding the file closed to everyone looks the same to SQLite as an ACL refusal.
        using var held = new FileStream(Path.Combine(temp.FullPath, AgentDatabase.FileName), FileMode.Open, FileAccess.ReadWrite, FileShare.None);
        var run = Cli(temp.FullPath, "pair-code");

        Assert.Equal(1, run.ExitCode);
        Assert.Contains("elevated", run.Stderr);
        Assert.Null(run.Code);
    }

    [Fact]
    public void RunMain_reads_settings_from_the_command_line_after_the_verb()
    {
        using var temp = new TempDirectory(create: false);
        using var stdout = new StringWriter();
        using var stderr = new StringWriter();

        var exit = AdminCli.RunMain(["pair-code", $"--PrintAgent:DataDirectory={temp.FullPath}"], stdout, stderr, TimeProvider.System);

        Assert.Equal(0, exit);
        Assert.True(File.Exists(Path.Combine(temp.FullPath, AgentDatabase.FileName)));
        Assert.Matches(@"\d{4}-\d{4}", stdout.ToString());
    }

    [Theory]
    [InlineData("pair-code", true)]
    [InlineData("unpair", true)]
    [InlineData("--PrintAgent:Port=1", false)]
    [InlineData("-x", false)]
    public void A_first_argument_that_is_a_word_selects_a_verb_and_an_option_does_not(string first, bool isCommand)
    {
        Assert.Equal(isCommand, AdminCli.IsCommand([first]));
    }

    [Fact]
    public void No_arguments_means_serve()
    {
        Assert.False(AdminCli.IsCommand([]));
    }
}
