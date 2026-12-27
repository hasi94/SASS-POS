<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DownloadEmployeeDocument;

/**
 * A verified document, ready to hand to a transport (T-038 AC-71).
 *
 * `stream` is positioned at the first byte (it was hashed, then rewound); the
 * caller reads it and closes it. `disposition` is always `attachment`: the
 * application never renders a stored file. Response headers (`no-store`,
 * `nosniff`, the disposition header itself) belong to the route layer (D-38).
 */
final readonly class DownloadEmployeeDocumentResult
{
    public const ATTACHMENT = 'attachment';

    /**
     * @param  resource  $stream
     */
    public function __construct(
        public string $documentId,
        public string $originalName,
        public string $mime,
        public int $sizeBytes,
        public mixed $stream,
        public string $disposition = self::ATTACHMENT,
    ) {}
}
