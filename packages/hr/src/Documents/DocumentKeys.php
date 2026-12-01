<?php

declare(strict_types=1);

namespace Flexipos\Hr\Documents;

use Flexipos\Kernel\Files\DocumentKey;
use Flexipos\Kernel\Files\DocumentStoreFailed;
use Flexipos\Kernel\Tenancy\TenantContext;

/**
 * The storage keys of HR documents (T-038 AC-70, D-10).
 *
 * A key is `<tenant>/hr/employee-documents/<ULID>`. **The tenant segment is
 * the current tenant's id, taken from the tenant context and from nowhere
 * else**, and the ULID is minted by the server: no part of a key comes from a
 * request. On the way back, {@see self::belongsToCurrentTenant()} is the one
 * test a stored `file_path` must pass before the store is asked for it: a
 * value that does not parse, names another tenant, or names another area is
 * foreign, and the caller answers `document_corrupt` without a store call.
 */
final class DocumentKeys
{
    /** The area every HR document key sits in. */
    public const AREA = 'hr/employee-documents';

    /**
     * @throws DocumentStoreFailed when the current tenant's id is not an acceptable key segment
     */
    public static function mint(TenantContext $tenant): string
    {
        return DocumentKey::mint($tenant->tenantId(), self::AREA);
    }

    /**
     * Whether a stored `file_path` is a well-formed HR document key of the
     * current tenant.
     */
    public static function belongsToCurrentTenant(string $stored, TenantContext $tenant): bool
    {
        try {
            $key = DocumentKey::parse($stored);
        } catch (DocumentStoreFailed) {
            return false;
        }

        return $key->tenantSegment() === $tenant->tenantId() && $key->area() === self::AREA;
    }
}
