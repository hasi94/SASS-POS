<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Consent;

/**
 * The one projection of a consent row (T-040 plan step 13, AC-69, AC-103):
 * every list and every audit row goes through here.
 */
final class ConsentView
{
    /**
     * @return array{id: string, created_at: string, updated_at: string, customer_id: string, channel: string, category: string, status: string, source: string, note: ?string, recorded_by: string}
     */
    public static function from(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
            'customer_id' => (string) $row->customer_id,
            'channel' => (string) $row->channel,
            'category' => (string) $row->category,
            'status' => (string) $row->status,
            'source' => (string) $row->source,
            'note' => $row->note === null ? null : (string) $row->note,
            'recorded_by' => (string) $row->recorded_by,
        ];
    }
}
