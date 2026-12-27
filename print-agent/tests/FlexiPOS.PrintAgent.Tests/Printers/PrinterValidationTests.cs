using System.Net;
using System.Net.Http.Json;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Printers;

/// <summary>AC-16: every rejected registration is a 422 naming the field and a detail code, and stores nothing.</summary>
public class PrinterValidationTests
{
    private static JsonObject Valid() => new()
    {
        ["name"] = "Front counter",
        ["type"] = "receipt",
        ["connection"] = "network",
        ["address"] = "192.168.1.50",
    };

    private static JsonObject With(Action<JsonObject> change)
    {
        var body = Valid();
        change(body);

        return body;
    }

    public static TheoryData<string, string, string, string> Cases()
    {
        var data = new TheoryData<string, string, string, string>();

        void Add(string label, Func<JsonObject> body, string path, string code, string id = "p1") =>
            data.Add(label, body().ToJsonString(), path, code + "|" + id);

        // type
        Add("type label", () => With(b => b["type"] = "label"), "type", "not_supported");
        Add("type a4", () => With(b => b["type"] = "a4"), "type", "not_supported");
        Add("type unknown", () => With(b => b["type"] = "thermal"), "type", "invalid");
        Add("type wrong json type", () => With(b => b["type"] = 5), "type", "invalid");
        Add("type uppercase", () => With(b => b["type"] = "Receipt"), "type", "invalid");
        Add("type missing", () => With(b => b.Remove("type")), "type", "required");
        Add("type null", () => With(b => b["type"] = null), "type", "required");

        // connection
        Add("connection bluetooth", () => With(b => b["connection"] = "bluetooth"), "connection", "not_supported");
        Add("connection unknown", () => With(b => b["connection"] = "serial"), "connection", "invalid");
        Add("connection missing", () => With(b => b.Remove("connection")), "connection", "required");

        // language
        Add("language zpl", () => With(b => b["language"] = "zpl"), "language", "not_supported");
        Add("language pdf", () => With(b => b["language"] = "pdf"), "language", "not_supported");
        Add("language unknown", () => With(b => b["language"] = "html"), "language", "invalid");

        // unknown fields
        Add("unknown field", () => With(b => b["colour"] = "red"), "colour", "unknown_field");
        Add("misspelt optional", () => With(b => b["paper_width"] = 58), "paper_width", "unknown_field");
        Add("camelCase name", () => With(b => b["paperWidthMm"] = 58), "paperWidthMm", "unknown_field");

        // paper width and characters per line
        Add("paper 57", () => With(b => b["paper_width_mm"] = 57), "paper_width_mm", "invalid");
        Add("paper 0", () => With(b => b["paper_width_mm"] = 0), "paper_width_mm", "invalid");
        Add("paper fraction", () => With(b => b["paper_width_mm"] = 80.5), "paper_width_mm", "invalid");
        Add("paper string", () => With(b => b["paper_width_mm"] = "80"), "paper_width_mm", "invalid");
        Add("cpl 19", () => With(b => b["chars_per_line"] = 19), "chars_per_line", "out_of_range");
        Add("cpl 81", () => With(b => b["chars_per_line"] = 81), "chars_per_line", "out_of_range");
        Add("cpl negative", () => With(b => b["chars_per_line"] = -1), "chars_per_line", "out_of_range");
        Add("cpl fraction", () => With(b => b["chars_per_line"] = 42.5), "chars_per_line", "invalid");

        // name
        Add("name empty", () => With(b => b["name"] = ""), "name", "required");
        Add("name too long", () => With(b => b["name"] = new string('x', 101)), "name", "too_long");
        Add("name missing", () => With(b => b.Remove("name")), "name", "required");
        Add("name number", () => With(b => b["name"] = 7), "name", "invalid");
        Add("model too long", () => With(b => b["model"] = new string('x', 101)), "model", "too_long");

        // printer id
        Add("id with dot", Valid, "printerId", "invalid", "bad.id");
        Add("id with space", Valid, "printerId", "invalid", "bad%20id");
        Add("id too long", Valid, "printerId", "invalid", new string('a', 65));
        Add("id with colon", Valid, "printerId", "invalid", "a%3Ab");

        // network address
        Add("address missing", () => With(b => b.Remove("address")), "address", "required");
        Add("address empty", () => With(b => b["address"] = ""), "address", "required");
        Add("address words", () => With(b => b["address"] = "not a host"), "address", "invalid");
        Add("address bare number", () => With(b => b["address"] = "1"), "address", "invalid");
        Add("address three octets", () => With(b => b["address"] = "192.168.1"), "address", "invalid");
        Add("address octet 999", () => With(b => b["address"] = "999.1.1.1"), "address", "invalid");
        Add("address port 0", () => With(b => b["address"] = "192.168.1.5:0"), "address", "out_of_range");
        Add("address port 65536", () => With(b => b["address"] = "192.168.1.5:65536"), "address", "out_of_range");
        Add("address port text", () => With(b => b["address"] = "192.168.1.5:abc"), "address", "invalid");
        Add("address url", () => With(b => b["address"] = "http://192.168.1.5"), "address", "invalid");
        Add("address public", () => With(b => b["address"] = "8.8.8.8"), "address", "address_not_allowed");
        Add("address public with port", () => With(b => b["address"] = "93.184.216.34:9100"), "address", "address_not_allowed");
        Add("address link local", () => With(b => b["address"] = "169.254.10.10"), "address", "address_not_allowed");
        Add("address multicast", () => With(b => b["address"] = "224.0.0.251"), "address", "address_not_allowed");
        Add("address loopback", () => With(b => b["address"] = "127.0.0.1"), "address", "address_not_allowed");
        Add("address localhost", () => With(b => b["address"] = "localhost"), "address", "address_not_allowed");
        Add("address localhost uppercase", () => With(b => b["address"] = "LocalHost:9100"), "address", "address_not_allowed");
        Add("address ipv6 loopback", () => With(b => b["address"] = "[::1]:9100"), "address", "address_not_allowed");
        Add("address ipv6 bare", () => With(b => b["address"] = "fe80::1"), "address", "address_not_allowed");
        Add("address ipv4 outside 172.16/12", () => With(b => b["address"] = "172.32.0.1"), "address", "address_not_allowed");

        // spooler address
        Add("usb name too long", () => With(b => { b["connection"] = "usb"; b["address"] = new string('x', 256); }), "address", "too_long");
        Add("os_driver name empty", () => With(b => { b["connection"] = "os_driver"; b["address"] = ""; }), "address", "required");

        return data;
    }

    private static async Task<HttpResponseMessage> Put(AgentFactory factory, string id, string json)
    {
        var client = (await Paired.PairAsync(factory)).Client;
        using var content = new StringContent(json, Encoding.UTF8, "application/json");

        return await client.PutAsync($"/v1/printers/{id}", content);
    }

    [Theory]
    [MemberData(nameof(Cases))]
    public async Task A_bad_registration_is_422_names_the_field_and_stores_nothing(string label, string json, string path, string codeAndId)
    {
        var (code, id) = (codeAndId.Split('|')[0], codeAndId.Split('|')[1]);
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var response = await Put(factory, id, json);
        var details = await ApiAssert.DetailsAsync(response);

        Assert.True(response.StatusCode == HttpStatusCode.UnprocessableEntity, label);
        Assert.Contains((path, code), details);
        Assert.Equal(0, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
    }

    [Fact]
    public async Task Every_problem_is_reported_at_once_not_just_the_first()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var body = With(b =>
        {
            b["type"] = "label";
            b["connection"] = "bluetooth";
            b["name"] = "";
            b["address"] = "8.8.8.8";
            b["extra"] = 1;
        });

        var details = await ApiAssert.DetailsAsync(await Put(factory, "p1", body.ToJsonString()));

        Assert.Contains(("type", "not_supported"), details);
        Assert.Contains(("connection", "not_supported"), details);
        Assert.Contains(("name", "required"), details);
        Assert.Contains(("extra", "unknown_field"), details);
    }

    [Fact]
    public async Task The_network_address_check_waits_for_a_valid_connection_so_one_mistake_is_not_reported_twice()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var body = With(b =>
        {
            b["connection"] = "bluetooth";
            b["address"] = "8.8.8.8";
        });

        var details = await ApiAssert.DetailsAsync(await Put(factory, "p1", body.ToJsonString()));

        Assert.Equal([("connection", "not_supported")], details);
    }

    [Theory]
    [InlineData("[]")]
    [InlineData("\"text\"")]
    [InlineData("5")]
    [InlineData("{not json")]
    public async Task A_body_that_is_not_a_json_object_is_422_at_the_root(string json)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var details = await ApiAssert.DetailsAsync(await Put(factory, "p1", json));

        Assert.Equal([("$", "invalid")], details);
    }

    [Fact]
    public async Task Messages_never_repeat_what_was_submitted()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var body = With(b =>
        {
            b["type"] = "marker-type-7c1e";
            b["address"] = "marker-host_7c1e";
            b["extra-marker-7c1e"] = true;
        });

        var response = await Put(factory, "p1", body.ToJsonString());
        var text = await response.Content.ReadAsStringAsync();

        // A field *name* is part of the path; a *value* is never echoed.
        Assert.DoesNotContain("marker-type-7c1e", text);
        Assert.DoesNotContain("marker-host_7c1e", text);
    }

    [Fact]
    public async Task Too_large_and_wrongly_typed_bodies_store_nothing_either()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        using var big = new StringContent("\"" + new string('x', 1024 * 1024) + "\"", Encoding.UTF8, "application/json");
        using var text = new StringContent(Valid().ToJsonString(), Encoding.UTF8, "text/plain");

        var tooLarge = await client.PutAsync("/v1/printers/p1", big);
        var wrongType = await client.PutAsync("/v1/printers/p1", text);

        Assert.Equal(HttpStatusCode.RequestEntityTooLarge, tooLarge.StatusCode);
        Assert.Equal(HttpStatusCode.UnsupportedMediaType, wrongType.StatusCode);
        Assert.Equal(0, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
    }

    [Fact]
    public async Task The_valid_baseline_is_accepted_so_every_case_above_fails_for_its_own_reason()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var response = await Put(factory, "p1", Valid().ToJsonString());

        Assert.Equal(HttpStatusCode.Created, response.StatusCode);
        Assert.Equal(1, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
        _ = JsonDocument.Parse(await response.Content.ReadAsStringAsync());
    }
}
