using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Rendering;

namespace FlexiPOS.PrintAgent.Queue;

/// <summary>A validated <c>POST /v1/jobs</c> body, ready to store.</summary>
internal sealed record JobSubmission(
    string JobId,
    string PrinterId,
    string DocumentType,
    int Copies,
    JobContent Content,
    byte[] CanonicalContent,
    byte[] Fingerprint)
{
    public const int MaxCopies = 10;

    /// <summary>
    /// Validates a job body, collecting every problem with its path (AC-30, AC-39). Unknown fields are rejected so a
    /// misspelt <c>copeis</c> cannot silently print one copy.
    /// </summary>
    public static JobSubmission? Parse(JsonElement body, List<ValidationError> errors)
    {
        var before = errors.Count;
        var fields = FieldReader.ForObject(body, "$", errors);

        if (fields is null)
        {
            return null;
        }

        var jobId = fields.ReadString("job_id", required: true, maxLength: int.MaxValue);
        var printerId = fields.ReadString("printer_id", required: true, maxLength: int.MaxValue);
        var documentType = fields.ReadChoice("document_type", required: true, DocumentTypes.All);
        var copies = fields.ReadInt("copies", required: false, min: 1, max: MaxCopies);
        JobContent? content = null;

        if (fields.Raw("content") is { } rawContent)
        {
            content = ContentParser.Parse(rawContent, "content", errors);
        }
        else
        {
            errors.Add(ValidationError.Required("content"));
        }

        fields.RejectUnknown();

        if (jobId is not null && !Identifiers.IsValid(jobId))
        {
            errors.Add(ValidationError.Invalid("job_id", "Must be 1 to 64 characters from A-Z, a-z, 0-9, _ and -."));
        }

        if (printerId is not null && !Identifiers.IsValid(printerId))
        {
            errors.Add(ValidationError.Invalid("printer_id", "Must be 1 to 64 characters from A-Z, a-z, 0-9, _ and -."));
        }

        if (errors.Count > before || jobId is null || printerId is null || documentType is null || content is null)
        {
            return null;
        }

        var canonical = ContentParser.Canonical(content);
        var effectiveCopies = copies ?? 1;

        return new JobSubmission(
            jobId,
            printerId,
            documentType,
            effectiveCopies,
            content,
            canonical,
            ComputeFingerprint(printerId, documentType, effectiveCopies, content.Format, canonical));
    }

    /// <summary>
    /// SHA-256 over printer, document type, copies, format and the canonical content, each length-prefixed so no
    /// two different tuples can concatenate to the same bytes. "Identical" means semantically identical (A-11): key
    /// order, whitespace and a default written out do not change it.
    /// </summary>
    public static byte[] ComputeFingerprint(string printerId, string documentType, int copies, string format, byte[] canonicalContent)
    {
        using var hash = IncrementalHash.CreateHash(HashAlgorithmName.SHA256);

        void Add(byte[] part)
        {
            hash.AppendData(BitConverter.GetBytes(part.Length));
            hash.AppendData(part);
        }

        Add(Encoding.UTF8.GetBytes(printerId));
        Add(Encoding.UTF8.GetBytes(documentType));
        Add(BitConverter.GetBytes(copies));
        Add(Encoding.UTF8.GetBytes(format));
        Add(canonicalContent);

        return hash.GetHashAndReset();
    }
}
