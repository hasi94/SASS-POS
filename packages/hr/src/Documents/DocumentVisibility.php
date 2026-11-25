<?php

declare(strict_types=1);

namespace Flexipos\Hr\Documents;

use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;

/**
 * Which documents an actor may see (T-038 AC-58, AC-72, AC-74, D-47).
 *
 * Two tiers: a **non-confidential** document needs `hr.documents.view`; a
 * **confidential** one needs that **and** `hr.documents.view_confidential`.
 * The second key adds to the first and never replaces it. A document the
 * actor may not see is *absent*, not forbidden: every caller answers
 * `not_found` for it, so existence is not disclosed.
 *
 * Read operations hold `hr.documents.view` as their operation key; the update
 * and delete operations hold `hr.documents.manage` and ask for the view tier
 * here (D-47), so a holder of `manage` alone sees no document at all.
 */
final readonly class DocumentVisibility
{
    private function __construct(
        private bool $view,
        private bool $confidential,
    ) {}

    public static function of(Authorize $authorize, ?string $actorId): self
    {
        return new self(
            $authorize->holds($actorId, HrPermissions::DOCUMENTS_VIEW),
            $authorize->holds($actorId, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL),
        );
    }

    /**
     * Whether a document of this confidentiality is visible.
     */
    public function admits(bool $isConfidential): bool
    {
        return $this->view && ($this->confidential || ! $isConfidential);
    }

    /**
     * Whether confidential documents may appear in a list: the list's
     * `WHERE` clause, not a filter applied afterwards.
     */
    public function showsConfidential(): bool
    {
        return $this->view && $this->confidential;
    }

    /**
     * Whether a change of `is_confidential` from `$from` to `$to` is allowed
     * (AC-74): marking a document confidential needs no extra key,
     * declassifying one needs `hr.documents.view_confidential`.
     */
    public function mayChangeConfidentiality(bool $from, bool $to): bool
    {
        return ! ($from && ! $to) || $this->confidential;
    }
}
