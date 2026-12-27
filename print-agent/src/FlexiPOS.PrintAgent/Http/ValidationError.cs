namespace FlexiPOS.PrintAgent.Http;

/// <summary>
/// One field-level problem inside a 422 <c>validation_failed</c> (contract section 3). The message is
/// fixed text: it never repeats the submitted value.
/// </summary>
internal sealed record ValidationError(string Path, string Code, string Message)
{
    public static ValidationError Required(string path) => new(path, DetailCodes.Required, "A value is required.");

    public static ValidationError Invalid(string path, string message = "The value is not valid.") =>
        new(path, DetailCodes.Invalid, message);

    public static ValidationError OutOfRange(string path, string message) => new(path, DetailCodes.OutOfRange, message);

    public static ValidationError TooLong(string path, string message) => new(path, DetailCodes.TooLong, message);

    public static ValidationError NotSupported(string path, string message) =>
        new(path, DetailCodes.NotSupported, message);

    public static ValidationError AddressNotAllowed(string path, string message) =>
        new(path, DetailCodes.AddressNotAllowed, message);

    public static ValidationError UnknownField(string path) =>
        new(path, DetailCodes.UnknownField, "This field is not defined here.");
}

/// <summary>The detail codes of contract section 3. Never top-level codes (D-30).</summary>
internal static class DetailCodes
{
    public const string Required = "required";
    public const string Invalid = "invalid";
    public const string OutOfRange = "out_of_range";
    public const string TooLong = "too_long";
    public const string NotSupported = "not_supported";
    public const string AddressNotAllowed = "address_not_allowed";
    public const string UnknownField = "unknown_field";
}
