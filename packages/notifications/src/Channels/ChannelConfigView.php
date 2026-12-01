<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Channels;

/**
 * The one projection of a channel config (T-040 plan Ruling 4, AC-20).
 *
 * **Every read, every list and every audit row goes through here**, so there
 * is exactly one place where a stored config becomes something a caller may
 * see. It drops `credentials` (the ciphertext) and the generated
 * `active_channel` marker, and says only whether credentials exist
 * (`has_credentials`) and when they were last replaced
 * (`credentials_updated_at`).
 */
final class ChannelConfigView
{
    /**
     * @return array{id: string, created_at: string, updated_at: string, channel: string, provider: string, from_address: ?string, settings: ?array<string, mixed>, is_active: bool, daily_limit: ?int, sent_today: int, sent_today_date: ?string, has_credentials: bool, credentials_updated_at: ?string}
     */
    public static function from(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
            'channel' => (string) $row->channel,
            'provider' => (string) $row->provider,
            'from_address' => $row->from_address === null ? null : (string) $row->from_address,
            'settings' => self::settings($row->settings),
            'is_active' => (bool) $row->is_active,
            'daily_limit' => $row->daily_limit === null ? null : (int) $row->daily_limit,
            'sent_today' => (int) $row->sent_today,
            'sent_today_date' => $row->sent_today_date === null ? null : (string) $row->sent_today_date,
            'has_credentials' => $row->credentials !== null,
            'credentials_updated_at' => $row->credentials_updated_at === null ? null : (string) $row->credentials_updated_at,
        ];
    }

    /**
     * The presence of credentials and nothing else: what the credentials
     * audit row records before and after a change (AC-103).
     *
     * @param  array<string, mixed>  $view
     * @return array{has_credentials: bool, credentials_updated_at: ?string}
     */
    public static function credentialsOf(array $view): array
    {
        return [
            'has_credentials' => (bool) $view['has_credentials'],
            'credentials_updated_at' => $view['credentials_updated_at'] === null ? null : (string) $view['credentials_updated_at'],
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    private static function settings(mixed $stored): ?array
    {
        if ($stored === null) {
            return null;
        }

        $decoded = json_decode((string) $stored, true);

        return is_array($decoded) ? $decoded : null;
    }
}
