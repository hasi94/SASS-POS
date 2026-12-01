<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;

/**
 * The strict parse of a clock event request, pure (T-041 plan Ruling 7 step 2,
 * AC-28, AC-30, AC-33, AC-37, D-9, D-56).
 *
 * **A request names its fields and nothing else**: `id`, `employee_id`, `type`,
 * `source`, `branch_id` and `occurred_at`. A caller `note` is an unknown field
 * (Q-16), and so is a `terminal_id`: the terminal comes from the transport's
 * authenticated token as a separate argument, never from the body, so a body
 * that tries to name one is `validation` like any other stray field.
 *
 * - `id` is optional, a well-formed ULID (upper-cased); without it the server
 *   mints one and the event is not replay-safe.
 * - `source` is one of the three **caller** values. `manual` and `system` are
 *   written by the system alone, and `biometric` and `import` are reserved.
 * - **`pos_terminal` needs the terminal argument, and `web` and `mobile` must
 *   not carry one.** `occurred_at` (an ISO 8601 UTC instant with a `Z`, to the
 *   millisecond) belongs to `pos_terminal` alone: a web or mobile event takes
 *   the server's time.
 * - `branch_id` is required for `web` and `mobile`; a `pos_terminal` event's
 *   branch is its terminal's, and a `branch_id` it also states must agree
 *   (judged by the handler, which can read the terminal).
 *
 * No message echoes a submitted value.
 */
final readonly class ClockEventInput
{
    /** @var list<string> */
    public const FIELDS = ['id', 'employee_id', 'type', 'source', 'branch_id', 'occurred_at'];

    /** The fields every event must carry. */
    private const REQUIRED = ['employee_id', 'type', 'source'];

    public function __construct(
        public ?string $id,
        public string $employeeId,
        public PunchType $type,
        public PunchSource $source,
        public ?string $branchId,
        public ?int $occurredAtMs,
        public ?string $terminalId,
    ) {}

    /**
     * @param  array<array-key, mixed>  $fields
     *
     * @throws HrRefused validation
     */
    public static function parse(array $fields, ?string $terminalId): self
    {
        Fields::only($fields, self::FIELDS);

        foreach (self::REQUIRED as $required) {
            if (! array_key_exists($required, $fields)) {
                throw HrRefused::validation($required, "The {$required} is required.");
            }
        }

        $employeeId = Input::id($fields['employee_id'], 'employee_id');
        $type = Input::enum($fields['type'], PunchType::class, 'type');
        $source = Input::enum($fields['source'], PunchSource::class, 'source');

        if (! $source->isCallerValue()) {
            throw HrRefused::validation('source', 'The source must be pos_terminal, web or mobile.');
        }

        $id = array_key_exists('id', $fields) ? Input::id($fields['id'], 'id') : null;
        $branchId = array_key_exists('branch_id', $fields) && $fields['branch_id'] !== null ? Input::id($fields['branch_id'], 'branch_id') : null;

        $terminal = self::terminal($source, $terminalId);

        if ($source !== PunchSource::PosTerminal && $branchId === null) {
            throw HrRefused::validation('branch_id', 'The branch_id is required for a web or mobile event.');
        }

        return new self($id, $employeeId, $type, $source, $branchId, self::occurredAt($fields, $source), $terminal);
    }

    /**
     * @throws HrRefused validation
     */
    private static function terminal(PunchSource $source, ?string $terminalId): ?string
    {
        if ($source === PunchSource::PosTerminal) {
            if ($terminalId === null) {
                throw HrRefused::validation('terminal_id', 'A pos_terminal event must come through an authenticated terminal.');
            }

            return Input::id($terminalId, 'terminal_id');
        }

        if ($terminalId !== null) {
            throw HrRefused::validation('terminal_id', 'A web or mobile event must not name a terminal.');
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     *
     * @throws HrRefused validation
     */
    private static function occurredAt(array $fields, PunchSource $source): ?int
    {
        if (! array_key_exists('occurred_at', $fields)) {
            return null;
        }

        if ($source !== PunchSource::PosTerminal) {
            throw HrRefused::validation('occurred_at', 'Only a pos_terminal event may carry a device time.');
        }

        $instant = is_string($fields['occurred_at']) ? WallClock::parseUtc($fields['occurred_at']) : null;

        if ($instant === null) {
            throw HrRefused::validation('occurred_at', 'The occurred_at must be an ISO 8601 UTC instant ending in Z, to the millisecond at most.');
        }

        return $instant;
    }
}
