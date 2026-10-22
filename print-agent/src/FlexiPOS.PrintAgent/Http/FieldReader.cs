using System.Text.Json;

namespace FlexiPOS.PrintAgent.Http;

/// <summary>
/// Reads the fields of one JSON object by hand, collecting every problem with its path (A-10). Bodies are not
/// bound by the framework because the contract wants exact paths (<c>content.blocks[2].align</c>), a detail code
/// per problem, and unknown fields rejected rather than ignored (D-22): a misspelt optional field must not fall
/// back to its default silently.
///
/// Every <c>Read*</c> call records the name as known; <see cref="RejectUnknown"/> then reports the rest.
/// A JSON <c>null</c> counts as absent. Messages are fixed text and never repeat the submitted value.
/// </summary>
internal sealed class FieldReader
{
    private readonly JsonElement _object;
    private readonly string _prefix;
    private readonly List<ValidationError> _errors;
    private readonly HashSet<string> _known = new(StringComparer.Ordinal);

    private FieldReader(JsonElement obj, string prefix, List<ValidationError> errors)
    {
        _object = obj;
        _prefix = prefix;
        _errors = errors;
    }

    /// <summary>
    /// A reader over <paramref name="element"/>, or null (after recording an error at <paramref name="path"/>)
    /// when it is not a JSON object.
    /// </summary>
    public static FieldReader? ForObject(JsonElement element, string path, List<ValidationError> errors)
    {
        if (element.ValueKind != JsonValueKind.Object)
        {
            errors.Add(ValidationError.Invalid(path, "Must be a JSON object."));

            return null;
        }

        return new FieldReader(element, path == "$" ? string.Empty : path, errors);
    }

    public string PathOf(string name) => _prefix.Length == 0 ? name : $"{_prefix}.{name}";

    /// <summary>Records a problem the caller found itself (a rule that spans fields or needs a lookup).</summary>
    public void Fail(ValidationError error) => _errors.Add(error);

    /// <summary>The raw property, or null when absent or JSON null. Marks the name known.</summary>
    public JsonElement? Raw(string name)
    {
        _known.Add(name);

        return _object.TryGetProperty(name, out var value) && value.ValueKind != JsonValueKind.Null ? value : null;
    }

    public string? ReadString(string name, bool required, int maxLength, int minLength = 1)
    {
        var path = PathOf(name);

        if (Raw(name) is not { } value)
        {
            if (required)
            {
                _errors.Add(ValidationError.Required(path));
            }

            return null;
        }

        if (value.ValueKind != JsonValueKind.String)
        {
            _errors.Add(ValidationError.Invalid(path, "Must be a string."));

            return null;
        }

        var text = value.GetString()!;

        if (text.Length < minLength)
        {
            // An empty string where text is needed is a missing value.
            _errors.Add(ValidationError.Required(path));

            return null;
        }

        if (text.Length > maxLength)
        {
            _errors.Add(ValidationError.TooLong(path, $"Must be at most {maxLength} characters."));

            return null;
        }

        return text;
    }

    /// <summary>An integer in [min, max]; a fraction, a string or a number too large is <c>invalid</c>, outside the range <c>out_of_range</c>.</summary>
    public int? ReadInt(string name, bool required, int min, int max)
    {
        var path = PathOf(name);

        if (Raw(name) is not { } value)
        {
            if (required)
            {
                _errors.Add(ValidationError.Required(path));
            }

            return null;
        }

        if (value.ValueKind != JsonValueKind.Number || !value.TryGetInt64(out var number))
        {
            _errors.Add(ValidationError.Invalid(path, "Must be a whole number."));

            return null;
        }

        if (number < min || number > max)
        {
            _errors.Add(ValidationError.OutOfRange(path, $"Must be between {min} and {max}."));

            return null;
        }

        return (int)number;
    }

    public bool? ReadBool(string name, bool required)
    {
        var path = PathOf(name);

        if (Raw(name) is not { } value)
        {
            if (required)
            {
                _errors.Add(ValidationError.Required(path));
            }

            return null;
        }

        if (value.ValueKind is not (JsonValueKind.True or JsonValueKind.False))
        {
            _errors.Add(ValidationError.Invalid(path, "Must be true or false."));

            return null;
        }

        return value.GetBoolean();
    }

    /// <summary>
    /// One of <paramref name="allowed"/>. A value in <paramref name="notSupported"/> is a known value this
    /// agent does not implement (<c>not_supported</c>); anything else is <c>invalid</c>.
    /// </summary>
    public string? ReadChoice(string name, bool required, IReadOnlyCollection<string> allowed, IReadOnlyCollection<string>? notSupported = null)
    {
        var path = PathOf(name);

        if (Raw(name) is not { } value)
        {
            if (required)
            {
                _errors.Add(ValidationError.Required(path));
            }

            return null;
        }

        var text = value.ValueKind == JsonValueKind.String ? value.GetString() : null;

        if (text is not null && allowed.Contains(text))
        {
            return text;
        }

        if (text is not null && notSupported is not null && notSupported.Contains(text))
        {
            _errors.Add(ValidationError.NotSupported(path, $"Not supported by this agent. Supported: {string.Join(", ", allowed)}."));
        }
        else
        {
            _errors.Add(ValidationError.Invalid(path, $"Must be one of {string.Join(", ", allowed)}."));
        }

        return null;
    }

    /// <summary>Records <c>unknown_field</c> for every property no <c>Read*</c> call asked for.</summary>
    public void RejectUnknown()
    {
        foreach (var property in _object.EnumerateObject())
        {
            if (!_known.Contains(property.Name))
            {
                _errors.Add(ValidationError.UnknownField(PathOf(property.Name)));
            }
        }
    }
}
