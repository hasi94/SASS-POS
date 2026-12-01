<?php

use Flexipos\Contracts\Notifications\NotificationRefusal;

/*
|--------------------------------------------------------------------------
| T-040b QA - the committed artefacts, read from disk (B6, B7, B13, B17)
|--------------------------------------------------------------------------
|
| Three things the developer's tests assert from the inside that nobody reads
| from the outside: the version literal in `.env.example` against the top of
| the committed catalogue, the committed OpenAPI document's notification
| operations, and the wire status of every refusal case derived FROM THE
| PLAN'S RULE (C-23), not from the production `match` it would otherwise just
| echo. `.env.example` is read as text; no real `.env` is touched.
*/

function qnctRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * @return array<string, mixed>
 */
function qnctOpenApi(): array
{
    /** @var array<string, mixed> $document */
    $document = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/api/openapi.v1.json'), true, 512, JSON_THROW_ON_ERROR);

    return $document;
}

it('B6, B7, C-14: .env.example names the catalogue\'s top version, and the top two entries are the expand then the contract file, neither destructive', function () {
    $catalogue = json_decode((string) file_get_contents(qnctRoot().'/database/catalogue/tenant_schema_versions.json'), true, 512, JSON_THROW_ON_ERROR);
    $top = end($catalogue);
    // The pair is found by name, not by position: tasks merged after T-040b put their own files above it.
    $byName = array_column($catalogue, null, 'migration');
    $contract = $byName['2026_11_20_004007_add_customer_communication_delivery_foreign_key'];
    $second = $byName['2026_11_20_004006_add_delivery_id_to_customer_communications_table'];

    preg_match_all('/^APP_REQUIRED_SCHEMA_VERSION=(\d+)\s*$/m', (string) file_get_contents(qnctRoot().'/.env.example'), $found);

    expect($found[1])->toHaveCount(1)
        ->and((int) $found[1][0])->toBe($top['version'])
        // 83 and 82 on the T-040 branch itself; renumbered on top of T-034's versions at merge.
        ->and($contract['version'])->toBe(100)
        ->and($contract['phase'])->toBe('contract')
        ->and($second['version'])->toBe(99)
        ->and($second['phase'])->toBe('expand')
        ->and($second['migration'])->toBe('2026_11_20_004006_add_delivery_id_to_customer_communications_table')
        ->and($contract['is_destructive'] || $second['is_destructive'])->toBeFalse()
        ->and($contract['requires_offline'] || $second['requires_offline'])->toBeFalse();

    // Versions are a gapless run, so no entry was skipped or hand-edited out.
    expect(array_column($catalogue, 'version'))->toBe(range(1, count($catalogue)));
});

it('B6, B7: the two migration files exist, and the contract file sorts immediately after its expand file in the tenant tree', function () {
    foreach (['2026_11_20_004006_add_delivery_id_to_customer_communications_table', '2026_11_20_004007_add_customer_communication_delivery_foreign_key'] as $name) {
        expect(is_file(qnctRoot().'/database/migrations-tenant/'.$name.'.php'))->toBeTrue($name);
    }

    $files = array_map('basename', glob(qnctRoot().'/database/migrations-tenant/*.php') ?: []);
    sort($files);

    // Last in the tree on the T-040 branch; tasks merged after it put their own files above, so the
    // assertion is the adjacency, which is what the expand-then-contract order needs.
    $position = array_search('2026_11_20_004006_add_delivery_id_to_customer_communications_table.php', $files, true);

    expect($position)->not->toBeFalse()
        ->and($files[$position + 1])->toBe('2026_11_20_004007_add_customer_communication_delivery_foreign_key.php');
});

it('B13: the committed OpenAPI document holds exactly the 22 notification operations, each behind bearer auth, with no send path and no template delete', function () {
    $document = qnctOpenApi();
    $operations = [];

    foreach ($document['paths'] as $path => $item) {
        if (! str_contains((string) $path, '/notifications/')) {
            continue;
        }

        foreach ($item as $method => $operation) {
            $operations[] = strtoupper($method).' '.$path;

            expect($operation['security'] ?? null)->toBe([['bearerAuth' => []]], $method.' '.$path);
        }
    }

    expect($operations)->toHaveCount(22)
        ->and($operations)->not->toContain('DELETE /api/v1/notifications/templates/{template}');

    foreach ($operations as $operation) {
        expect(str_contains(strtolower($operation), 'send') ? $operation : null)->toBeNull();
    }
});

it('B13, C-23: every refusal case is declared in the committed document as notifications.<value>, once, with the status the plan\'s rule gives it', function () {
    $declared = [];

    foreach (qnctOpenApi()['x-error-codes'] as $entry) {
        if (($entry['module'] ?? '') === 'notifications') {
            $declared[$entry['code']][] = $entry['status'];
        }
    }

    $expected = [];

    foreach (NotificationRefusal::cases() as $case) {
        $value = $case->value;

        $expected['notifications.'.$value] = match (true) {
            $value === 'not_permitted' => 403,
            $value === 'not_found', str_ends_with($value, '_not_found') => 404,
            str_ends_with($value, '_exists'), str_starts_with($value, 'already_'),
            in_array($value, ['channel_already_active', 'config_active', 'invalid_transition', 'delivery_expired', 'idempotency_key_conflict', 'delivery_corrupt'], true) => 409,
            $value === 'encryption_unavailable' => 503,
            $value === 'credentials_undecryptable' => 500,
            default => 422,
        };
    }

    $actual = array_map(static fn (array $statuses): int => $statuses[0], $declared);

    expect(array_keys($declared))->toEqualCanonicalizing(array_keys($expected));

    foreach ($declared as $code => $statuses) {
        expect($statuses)->toHaveCount(1, $code);
    }

    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected);
});
