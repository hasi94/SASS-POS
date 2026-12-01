<?php

declare(strict_types=1);

namespace Flexipos\Organization\Features\SyncSettingsRegistry;

use Flexipos\Contracts\Organization\DeclaresSettings;
use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Organization\Exceptions\OrganizationRefused;
use Flexipos\Organization\Support\SettingsRules;
use Flexipos\Organization\Support\TenantConnection;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;

/**
 * Make the tenant's `settings_registry` say what the booted providers declare
 * (T-041 plan Ruling 6, D-42, AC-12).
 *
 * The only writer of the registry, and the permission sync's shape:
 *
 * - **It never deletes a key.** A key no provider declares any more is left
 *   where it is, with every override of it intact, because the commonest cause
 *   of a key vanishing is a module not booted in this process, which is a
 *   deployment fact and not a decision to drop a setting.
 * - **It never takes a key from another module.** A row whose `module` differs
 *   from the declaration's is refused and left alone.
 * - **It refuses a declaration that contradicts itself**: a registry row
 *   outside the closed rule vocabulary, or a default that fails its own rules
 *   (checked by the very {@see SettingsRules} the write path uses, so there is
 *   no second validator). A key two providers declare differently is refused,
 *   both declarations dropped; one they declare identically is one key.
 * - **One transaction.** Either every accepted declaration lands or none does.
 *   The declaration set is read **before** the transaction opens.
 * - **It is idempotent.** A stored row equal to its declaration is untouched.
 *   Equality compares the JSON columns by value with object keys ordered, so
 *   the engine's own normalisation of JSON is not read as a change.
 *
 * `is_secret` and `plugin_name` are never declared by a module and never
 * written by this sync: an inserted row carries `false` and null, and an
 * existing row's two columns are left as they are.
 */
final class SyncSettingsRegistryHandler implements SettingsRegistrySync
{
    public function __construct(
        private readonly Application $app,
        private readonly TenantConnection $tenant,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return list<string>
     */
    public function sync(): array
    {
        return $this->handle(new SyncSettingsRegistry)->refused;
    }

    public function handle(SyncSettingsRegistry $command): SyncSettingsRegistryResult
    {
        [$declared, $refused] = $this->declarations();

        return $this->tenant->get()->transaction(function (Connection $connection) use ($declared, $refused): SyncSettingsRegistryResult {
            $inserted = [];
            $updated = [];
            $unchanged = [];

            foreach ($declared as $key => $declaration) {
                if (! $this->defaultHoldsItsOwnRules($declaration)) {
                    $refused[] = $key;

                    continue;
                }

                $stored = $connection->table('settings_registry')->where('key', $key)->first();

                if ($stored === null) {
                    $connection->table('settings_registry')->insert([
                        'key' => $key,
                        'module' => $declaration->module,
                        'type' => $declaration->type,
                        'default_value' => $declaration->default === null ? null : $this->encode($declaration->default),
                        'validation' => $declaration->validation === [] ? null : $this->encode($declaration->validation),
                        'sync_to_pos' => $declaration->syncToPos,
                        'is_secret' => false,
                        'plugin_name' => null,
                    ]);

                    $inserted[] = $key;

                    continue;
                }

                if ((string) $stored->module !== $declaration->module) {
                    $refused[] = $key;

                    continue;
                }

                if ($this->matches($stored, $declaration)) {
                    $unchanged[] = $key;

                    continue;
                }

                $connection->table('settings_registry')->where('key', $key)->update([
                    'type' => $declaration->type,
                    'default_value' => $declaration->default === null ? null : $this->encode($declaration->default),
                    'validation' => $declaration->validation === [] ? null : $this->encode($declaration->validation),
                    'sync_to_pos' => $declaration->syncToPos,
                ]);

                $updated[] = $key;
            }

            sort($inserted);
            sort($updated);
            sort($unchanged);

            return new SyncSettingsRegistryResult($inserted, $updated, $unchanged, array_values(array_unique($refused)));
        });
    }

    /**
     * Every declaration of the booted providers, by key, and the keys two
     * providers declare differently.
     *
     * @return array{0: array<string, SettingDeclaration>, 1: list<string>}
     */
    private function declarations(): array
    {
        /** @var array<string, SettingDeclaration> $declared */
        $declared = [];
        $conflicting = [];

        foreach ($this->app->getProviders(DeclaresSettings::class) as $provider) {
            if (! $provider instanceof DeclaresSettings) {
                continue;
            }

            foreach ($provider->settingDeclarations() as $declaration) {
                $key = $declaration->key;

                if (isset($declared[$key]) && $this->canonical($this->shapeOf($declared[$key])) !== $this->canonical($this->shapeOf($declaration))) {
                    $conflicting[$key] = true;

                    continue;
                }

                $declared[$key] = $declaration;
            }
        }

        foreach (array_keys($conflicting) as $key) {
            unset($declared[$key]);
        }

        ksort($declared);

        return [$declared, array_keys($conflicting)];
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeOf(SettingDeclaration $declaration): array
    {
        return [
            'module' => $declaration->module,
            'type' => $declaration->type,
            'default' => $declaration->default,
            'validation' => $declaration->validation,
            'sync_to_pos' => $declaration->syncToPos,
        ];
    }

    /**
     * Whether the declared rules are inside the vocabulary and the declared
     * default passes them. A null default is allowed: the registry column is
     * nullable and a setting may be declared with no default.
     */
    private function defaultHoldsItsOwnRules(SettingDeclaration $declaration): bool
    {
        $row = (object) [
            'key' => $declaration->key,
            'type' => $declaration->type,
            'validation' => $declaration->validation === [] ? null : $this->encode($declaration->validation),
        ];

        try {
            $definition = SettingsRules::definition($row, $this->logger);

            if ($declaration->default !== null) {
                SettingsRules::check($declaration->default, $definition, $declaration->key);
            }
        } catch (OrganizationRefused) {
            return false;
        }

        return true;
    }

    private function matches(object $stored, SettingDeclaration $declaration): bool
    {
        return (string) $stored->type === $declaration->type
            && (bool) $stored->sync_to_pos === $declaration->syncToPos
            && $this->canonical($this->decode($stored->default_value)) === $this->canonical($declaration->default)
            && $this->canonical($this->decode($stored->validation) ?? []) === $this->canonical($declaration->validation);
    }

    private function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function decode(mixed $stored): mixed
    {
        return $stored === null ? null : json_decode((string) $stored, true);
    }

    /**
     * A value as one string, with every object's keys in order, so two
     * spellings of the same JSON compare equal.
     */
    private function canonical(mixed $value): string
    {
        return $this->encode($this->ordered($value));
    }

    private function ordered(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map($this->ordered(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
