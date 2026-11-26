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
        if (str_starts_with($path, 'packages/notifications/src/') || in_array($path, $own, true)) {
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

/**
 * No code deletes a delivery, the writer included (T-040b narrows this to the purge).
 *
 * @return list<string>
 */
function notifScanDeliveriesDelete(string $root): array
{
    $found = [];

    foreach (notifScanProduction($root) as $path => $source) {
        $names = notifScanTablesInSource($source, ['deliveries']) !== [];

        foreach (notifScanLiterals($source) as $literal) {
            if (preg_match('/\b(?:delete\s+from|truncate(?:\s+table)?)\s+[`"\']?deliveries\b/i', $literal) === 1) {
                $found[] = $path.': raw delete on deliveries';
            }
        }

        if ($names && preg_match('/(?:->|::)(?:delete|truncate|forceDelete)\s*\(/', SourceRules::codeOnly($source)) === 1) {
            $found[] = $path.': names deliveries and calls delete';
        }
    }

    return array_values(array_unique($found));
}
