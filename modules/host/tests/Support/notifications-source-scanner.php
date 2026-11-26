<?php

use Flexipos\Kernel\Schema\Support\SourceRules;

/*
|--------------------------------------------------------------------------
| The scanner behind QaNotificationsSourceRulesTest (T-040 step 19)
|--------------------------------------------------------------------------
|
| Every function takes the repository root, so a control can run the same
| rule over a temporary tree that mirrors the real layout. Production code
| is read through `SourceRules::codeOnly`, so a docblock that describes a
| forbidden thing is never a finding.
|
| What the table scan does and does not see. It reads every string literal
| (single quoted, double quoted, and the pieces of heredocs and interpolated
| strings), and reports one that names a notifications table as a bare name,
| as `name as alias` or `name alias`, as `name.column`, or after a raw SQL
| keyword. Because it keys on the literal and not on a call, a name passed
| to `table(`, `from(`, `join(`, `leftJoin(` or a helper of any shape is found
| alike. It does NOT see a name assembled at run time (concatenated
| fragments, a value read from configuration or the database), or a model
| class whose table comes from its class name.
*/

const NOTIF_SCAN_TABLES = ['deliveries', 'channel_configs', 'notification_templates', 'notifications', 'notification_consents'];

const NOTIF_SCAN_WRITER = 'packages/notifications/src/Deliveries/DeliveryWriter.php';

/**
 * T-040b's contract migration (C-17). It names `deliveries` twice, in its
 * data-clean pre-check and in the `on('deliveries')` of the one key it adds, so
 * the table-name rule exempts it **by exact path, for that rule only**. It is
 * deliberately not one of {@see notifScanOwnMigrations}'s five, which also feed
 * the seeds-nothing and writer rules.
 */
const NOTIF_SCAN_KEY_MIGRATION = 'modules/host/database/migrations-tenant/2026_11_20_004007_add_customer_communication_delivery_foreign_key.php';

/**
 * @return list<string> absolute directories holding production code
 */
function notifScanRoots(string $root): array
{
    $roots = [];

    foreach (['packages/*/src', 'modules/*/src'] as $pattern) {
        foreach (glob($root.'/'.$pattern, GLOB_ONLYDIR) ?: [] as $directory) {
            $roots[] = $directory;
        }
    }

    foreach (['modules/host/app', 'modules/host/database'] as $relative) {
        if (is_dir($root.'/'.$relative)) {
            $roots[] = $root.'/'.$relative;
        }
    }

    return $roots;
}

/**
 * Every PHP file under the production roots, relative path => raw source.
 *
 * @return array<string, string>
 */
function notifScanProduction(string $root): array
{
    $files = [];

    foreach (notifScanRoots($root) as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            $files[$relative] = (string) file_get_contents($file->getPathname());
        }
    }

    ksort($files);

    return $files;
}

/**
 * @return list<string> the string literals of one source, quotes removed
 */
function notifScanLiterals(string $source): array
{
    $literals = [];

    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            continue;
        }

        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $literals[] = substr($token[1], 1, -1);
        } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
            $literals[] = $token[1];
        }
    }

    return $literals;
}

/**
 * The notification tables one literal names, in any of the shapes.
 *
 * @param  list<string>  $tables
 * @return list<string>
 */
function notifScanTablesIn(string $literal, array $tables = NOTIF_SCAN_TABLES): array
{
    $found = [];

    foreach ($tables as $table) {
        $name = preg_quote($table, '/');

        $named = preg_match('/\A\s*[`"]?'.$name.'[`"]?(?:\s+(?:as\s+)?[A-Za-z_]\w*)?\s*\z/i', $literal) === 1
            || preg_match('/\A\s*[`"]?'.$name.'[`"]?\.[`"]?[\w*]+[`"]?\s*\z/i', $literal) === 1
            || preg_match('/\b(?:from|join|into|update|table|references)\s+[`"\']?'.$name.'\b/i', $literal) === 1;

        if ($named) {
            $found[] = $table;
        }
    }

    return $found;
}

/**
 * The notification tables one source names. A whole literal is read in every
 * shape; the piece of an interpolated string or a heredoc only after a raw SQL
 * keyword, because a piece such as " deliveries" in a sentence is prose.
 *
 * @param  list<string>  $tables
 * @return list<string>
 */
function notifScanTablesInSource(string $source, array $tables = NOTIF_SCAN_TABLES): array
{
    $found = [];

    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            continue;
        }

        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $found = [...$found, ...notifScanTablesIn(substr($token[1], 1, -1), $tables)];
        } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
            foreach ($tables as $table) {
                if (preg_match('/\b(?:from|join|into|update|table|references)\s+[`"\']?'.preg_quote($table, '/').'\b/i', $token[1]) === 1) {
                    $found[] = $table;
                }
            }
        }
    }

    return array_values(array_unique($found));
}

/**
 * @return list<string> the T-040 table migrations, which may name their own tables
 */
function notifScanOwnMigrations(string $root): array
{
    $own = [];

    foreach (array_keys(notifScanProduction($root)) as $path) {
        if (preg_match('#\Amodules/host/database/migrations-tenant/\d{4}_\d{2}_\d{2}_00400[1-5]_create_#', $path) === 1) {
            $own[] = $path;
        }
    }

    return $own;
}

/**
 * Outside the package's own source and its five migrations, no code names a notification table.
 *
 * @return list<string> "path: table"
 */
function notifScanTableNames(string $root): array
{
    $own = notifScanOwnMigrations($root);
    $found = [];

    foreach (notifScanProduction($root) as $path => $source) {
        if (str_starts_with($path, 'packages/notifications/src/') || in_array($path, $own, true) || $path === NOTIF_SCAN_KEY_MIGRATION) {
            continue;
        }

        foreach (notifScanTablesInSource($source) as $table) {
            $found[] = $path.': '.$table;
        }
    }

    return array_values(array_unique($found));
}

const NOTIF_SCAN_WRITE_VERBS = '/(?:->|::)(?:insert|insertGetId|insertOrIgnore|insertUsing|upsert|update|updateOrInsert|increment|decrement|delete|truncate|forceDelete)\s*\(/';

/**
 * One writer of `deliveries`: a file other than `DeliveryWriter` that names
 * the table holds no write call, no raw write statement, and hands out no
 * query builder, so nothing can write through it.
 *
 * @return list<string>
 */
function notifScanDeliveriesWriter(string $root): array
{
    $own = notifScanOwnMigrations($root);
    $found = [];

    foreach (notifScanProduction($root) as $path => $source) {
        if ($path === NOTIF_SCAN_WRITER || in_array($path, $own, true)) {
            continue;
        }

        $code = SourceRules::codeOnly($source);
        $names = notifScanTablesInSource($source, ['deliveries']) !== [];

        foreach (notifScanLiterals($source) as $literal) {
            if (preg_match('/\b(?:update|insert\s+into|replace\s+into|delete\s+from|truncate(?:\s+table)?)\s+[`"\']?deliveries\b/i', $literal) === 1) {
                $found[] = $path.': raw write statement on deliveries';
            }
        }

        if (! $names) {
            continue;
        }

        if (preg_match(NOTIF_SCAN_WRITE_VERBS, $code) === 1) {
            $found[] = $path.': names deliveries and calls a write verb';
        }

        if (preg_match('/(?:public|protected)\s+(?:static\s+)?function\s+\w+\s*\([^)]*\)\s*:\s*\\\\?(?:[\w\\\\]*\\\\)?Builder\b/', $code) === 1) {
            $found[] = $path.': names deliveries and returns a query builder';
        }
    }

    return array_values(array_unique($found));
}

const NOTIF_SCAN_PURGER = 'packages/notifications/src/Features/PurgeDeliveries/PurgeDeliveriesHandler.php';

const NOTIF_SCAN_DELETE_VERBS = '/(?:->|::)(?:delete|truncate|forceDelete)\s*\(/';

/**
 * One deleter of `deliveries` (T-040b C-1): no code deletes a delivery except
 * `DeliveryWriter::deletePurgeable`, and no file but `PurgeDeliveriesHandler`
 * calls that method. A raw `delete from` or `truncate` statement is reported
 * in every file, the writer included; a delete verb anywhere else in the
 * writer, outside the one method, is reported as well.
 *
 * @return list<string>
 */
function notifScanDeliveriesDelete(string $root): array
{
    $found = [];

    foreach (notifScanProduction($root) as $path => $source) {
        $code = SourceRules::codeOnly($source);
        $names = notifScanTablesInSource($source, ['deliveries']) !== [];

        foreach (notifScanLiterals($source) as $literal) {
            if (preg_match('/\b(?:delete\s+from|truncate(?:\s+table)?)\s+[`"\']?deliveries\b/i', $literal) === 1) {
                $found[] = $path.': raw delete on deliveries';
            }
        }

        if ($path === NOTIF_SCAN_WRITER) {
            $body = notifScanMethods($code)['deletePurgeable'] ?? '';
            $elsewhere = $body === '' ? $code : str_replace($body, '', $code);

            if ($names && preg_match(NOTIF_SCAN_DELETE_VERBS, $elsewhere) === 1) {
                $found[] = $path.': deletes outside deletePurgeable';
            }

            // Inside the one method only a plain `delete(` is allowed, never a truncate.
            if ($names && preg_match('/(?:->|::)(?:truncate|forceDelete)\s*\(/', $code) === 1) {
                $found[] = $path.': truncates';
            }
        } elseif ($names && preg_match(NOTIF_SCAN_DELETE_VERBS, $code) === 1) {
            $found[] = $path.': names deliveries and calls delete';
        }

        // The method's one caller: the definition itself is not a call.
        $withoutDefinition = (string) preg_replace('/\bfunction\s+deletePurgeable\b/', '', $code);

        if ($path !== NOTIF_SCAN_PURGER && str_contains($withoutDefinition, 'deletePurgeable')) {
            $found[] = $path.': calls deletePurgeable';
        }
    }

    return array_values(array_unique($found));
}

/**
 * The inbox slices read and write only the actor's own rows (T-040b step 24,
 * C-9, T-040 step 24).
 *
 * - `InboxRows` names the `notifications` table in exactly one place, its
 *   `own()` method, and every other method of the class goes through `own(`,
 *   so each statement is filtered by the employee the caller passes;
 * - the three inbox commands take no parameter that names an employee or a
 *   recipient, so nothing a caller supplies can pick whose inbox is read;
 * - no inbox handler names `recipient_employee_id`, and each reads the actor
 *   from its command;
 * - no file of an inbox slice names the `notifications` table itself.
 *
 * @return list<string>
 */
function notifScanInboxActor(string $root): array
{
    $found = [];
    $base = 'packages/notifications/src/';
    $rowsPath = $base.'Inbox/InboxRows.php';
    $slices = ['ListMyNotifications', 'MarkNotificationRead', 'MarkAllNotificationsRead'];

    $files = notifScanProduction($root);

    if (! isset($files[$rowsPath])) {
        return [$rowsPath.': file is missing'];
    }

    $rows = SourceRules::codeOnly($files[$rowsPath]);
    $methods = notifScanMethods($rows);

    foreach ($methods as $name => $body) {
        $tableUses = substr_count($body, "table('notifications')") + substr_count($body, 'table("notifications")');

        if ($name === 'own') {
            if ($tableUses !== 1 || ! str_contains($body, "'recipient_employee_id'")) {
                $found[] = $rowsPath.': own() does not build the one employee-filtered query';
            }

            continue;
        }

        if ($tableUses > 0) {
            $found[] = $rowsPath.': '.$name.' names the table outside own()';
        }

        if ($name !== '__construct' && ! str_contains($body, '$this->own(')) {
            $found[] = $rowsPath.': '.$name.' does not go through own()';
        }
    }

    if (! isset($methods['own'])) {
        $found[] = $rowsPath.': has no own() method';
    }

    foreach ($slices as $slice) {
        foreach ($files as $path => $source) {
            if (! str_starts_with($path, $base.'Features/'.$slice.'/')) {
                continue;
            }

            $code = SourceRules::codeOnly($source);
            $file = basename($path, '.php');

            if (notifScanTablesInSource($source, ['notifications']) !== []) {
                $found[] = $path.': names the notifications table';
            }

            if ($file === $slice) {
                if (preg_match('/function\s+__construct\s*\((.*?)\)\s*\{/s', $code, $constructor) === 1
                    && preg_match('/\$\w*(?:employee|recipient)\w*/i', $constructor[1]) === 1) {
                    $found[] = $path.': the command takes an employee or recipient';
                }
            }

            if (str_ends_with($file, 'Handler')) {
                if (str_contains($code, 'recipient_employee_id')) {
                    $found[] = $path.': names recipient_employee_id';
                }

                if (! str_contains($code, '->actorId')) {
                    $found[] = $path.': does not read the actor from its command';
                }
            }
        }
    }

    return array_values(array_unique($found));
}
