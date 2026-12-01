<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Http\Request;

/**
 * Reading a submitted value for a notifications endpoint, in one place
 * (T-040b C-25).
 *
 * **URL values arrive as strings.** The notifications handlers refuse a
 * delivery id, a page limit or a boolean filter that is not already of the
 * right PHP type, so a JSON body can be judged strictly (a JSON string `"5"`
 * is still refused, B1). A route segment or a query value can only ever be a
 * string, so the controller converts the **exact textual shapes** a client
 * can send for a number or a flag, and passes anything else through
 * unchanged, so the handler refuses it by name (`validation` naming the
 * field, or `page_size_invalid`). Nothing here refuses and nothing guesses:
 * `"05"`, `" 5"`, `"5.0"` and `"1e3"` are not whole numbers and stay strings.
 *
 * Bodies are read as {@see AccessInput::fields()} reads them: the decoded
 * JSON, or the POST bag, and never the query string.
 */
final class NotificationsInput
{
    /**
     * The shape of a whole number: at most 19 digits, no leading zero. A 19
     * digit string can still exceed the integer maximum, and a cast would cap
     * it there silently, so {@see self::integer()} also checks the round trip.
     */
    private const WHOLE_NUMBER = '/\A[1-9][0-9]{0,18}\z/';

    /**
     * A digit-only string without a leading zero, within the integer range,
     * becomes an int; any other value, including a digit string above the
     * integer maximum, is returned as it came, so the handler refuses it.
     */
    public static function integer(mixed $value): mixed
    {
        if (is_string($value) && preg_match(self::WHOLE_NUMBER, $value) === 1 && (string) (int) $value === $value) {
            return (int) $value;
        }

        return $value;
    }

    /**
     * `1` or `true` becomes true, `0` or `false` becomes false, and any other
     * value is returned as it came (so the handler refuses it).
     */
    public static function flag(mixed $value): mixed
    {
        return match ($value) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => $value,
        };
    }

    /**
     * The `limit` query value, converted; null when absent.
     */
    public static function limit(Request $request): mixed
    {
        return self::integer($request->query('limit'));
    }

    /**
     * The `cursor` query value as it came; null when absent.
     */
    public static function cursor(Request $request): mixed
    {
        return $request->query('cursor');
    }

    /**
     * Every query value except the paging ones, as the filters of a list or a
     * count, with the named flag filters converted. An unknown filter is not
     * dropped here: the handler refuses it by name.
     *
     * @param  list<string>  $flags  the filters that are booleans (`is_active`)
     * @return array<string, mixed>
     */
    public static function filters(Request $request, array $flags = []): array
    {
        $filters = [];

        foreach ($request->query() as $key => $value) {
            $key = (string) $key;

            if ($key === 'limit' || $key === 'cursor') {
                continue;
            }

            $filters[$key] = in_array($key, $flags, true) ? self::flag($value) : $value;
        }

        return $filters;
    }

    /**
     * The submitted body, whole, for the slices that judge the field set
     * themselves.
     *
     * @return array<string, mixed>
     */
    public static function fields(Request $request): array
    {
        return AccessInput::fields($request);
    }
}
