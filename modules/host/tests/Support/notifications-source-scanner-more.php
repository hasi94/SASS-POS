<?php

use Flexipos\Kernel\Schema\Support\SourceRules;

/*
|--------------------------------------------------------------------------
| The second half of the T-040 step 19 scanner
|--------------------------------------------------------------------------
|
| Locked reads, the encrypter, the internal transition, regex anchors, the
| purity of the published contracts and the migrations that seed nothing.
| Same shape as notifications-source-scanner.php: a repository root in,
| a list of findings out.
*/

/**
 * The method bodies of one source, name => body (closures are part of the
 * body of the method that holds them).
 *
 * @return array<string, string>
 */
function notifScanMethods(string $code): array
{
    $methods = [];

    if (preg_match_all('/\bfunction\s+(\w+)\s*\(/', $code, $matches, PREG_OFFSET_CAPTURE) === false) {
        return $methods;
    }

    foreach ($matches[1] as [$name, $offset]) {
        $open = strpos($code, '{', (int) $offset);
        $end = strpos($code, ';', (int) $offset);

        if ($open === false || ($end !== false && $end < $open)) {
            continue;
        }

        $depth = 0;
        $length = strlen($code);

        for ($i = $open; $i < $length; $i++) {
            $depth += $code[$i] === '{' ? 1 : ($code[$i] === '}' ? -1 : 0);

            if ($depth === 0) {
                $methods[$name] = substr($code, $open, $i - $open + 1);

                break;
            }
        }
    }

    return $methods;
}

const NOTIF_SCAN_TERMINAL_READ = '/(?<!tenant)(?<!\$this)->(?:first|get|exists|doesntExist|count|value|pluck|sole|find|max|min|sum|avg|cursor|lazy)\s*\(/';

/**
 * Every terminal read in a rows class, outside a method named `*Unlocked`,
 * chains a lock in its own statement.
 *
 * @param  list<string>  $rowsFiles  relative paths
 * @return list<string>
 */
function notifScanLockedReads(string $root, array $rowsFiles): array
{
    $found = [];

    foreach ($rowsFiles as $relative) {
        $path = $root.'/'.$relative;

        if (! is_file($path)) {
            $found[] = $relative.': file is missing';

            continue;
        }

        foreach (notifScanMethods(SourceRules::codeOnly((string) file_get_contents($path))) as $name => $body) {
            if (str_ends_with($name, 'Unlocked')) {
                continue;
            }

            foreach (explode(';', $body) as $statement) {
                if (preg_match(NOTIF_SCAN_TERMINAL_READ, $statement) === 1 && preg_match('/->(?:lockForUpdate|sharedLock)\s*\(/', $statement) !== 1) {
                    $found[] = $relative.': '.$name.' reads without a lock';
                }
            }
        }
    }

    return array_values(array_unique($found));
}

/**
 * A write slice reads through its rows class, never with a builder verb of its own.
 *
 * @return list<string>
 */
function notifScanWriteSlices(string $root): array
{
    $found = [];
    $base = 'packages/notifications/src/Features/';

    foreach (notifScanProduction($root) as $path => $source) {
        if (! str_starts_with($path, $base)) {
            continue;
        }

        $slice = explode('/', substr($path, strlen($base)))[0];

        if (preg_match('/\A(?:List|Get|Count)/', $slice) === 1) {
            continue;
        }

        if (preg_match(NOTIF_SCAN_TERMINAL_READ, SourceRules::codeOnly($source)) === 1) {
            $found[] = $path.': a write slice calls a terminal read';
        }
    }

    return $found;
}

/**
 * Only `CredentialVault` names the encrypter.
 *
 * @return list<string>
 */
function notifScanEncrypter(string $root): array
{
    $found = [];
    $pattern = '/\bCrypt\b|[Ee]ncrypter|encryptString|decryptString|\b(?:encrypt|decrypt)\s*\(|Illuminate\\\\Encryption|Illuminate\\\\Contracts\\\\Encryption/';

    foreach (notifScanProduction($root) as $path => $source) {
        if (! str_starts_with($path, 'packages/notifications/src/') || $path === 'packages/notifications/src/Channels/CredentialVault.php') {
            continue;
        }

        if (preg_match($pattern, SourceRules::codeOnly($source)) === 1) {
            $found[] = $path;
        }
    }

    return $found;
}

/**
 * `recordProviderOutcome` is called from nowhere under a `src` directory.
 *
 * @return list<string>
 */
function notifScanInternalTransition(string $root): array
{
    $found = [];

    foreach (notifScanProduction($root) as $path => $source) {
        $code = (string) preg_replace('/\bfunction\s+recordProviderOutcome\b/', '', SourceRules::codeOnly($source));

        if (str_contains($code, 'recordProviderOutcome')) {
            $found[] = $path;
        }
    }

    return $found;
}

/**
 * A regex literal anchored with a bare `$` accepts a trailing newline: only
 * `\z`, or `$` with the `D` flag, closes a pattern.
 *
 * @return list<string>
 */
function notifScanRegexAnchors(string $root): array
{
    $found = [];

    foreach (notifScanProduction($root) as $path => $source) {
        if (! str_starts_with($path, 'packages/notifications/src/')) {
            continue;
        }

        foreach (notifScanLiterals($source) as $literal) {
            if (preg_match('/\A([\/#~!%@|]).*(?<!\\\\)\$\1([A-Za-z]*)\z/s', $literal, $m) === 1 && ! str_contains($m[2], 'D')) {
                $found[] = $path.': '.$literal;
            }
        }
    }

    return $found;
}

/**
 * The published notification contracts import the contracts and PHP core only.
 *
 * @return list<string>
 */
function notifScanContractsPurity(string $root): array
{
    $found = [];
    $directory = $root.'/packages/contracts/src/Notifications';

    if (! is_dir($directory)) {
        return ['packages/contracts/src/Notifications is missing'];
    }

    foreach (glob($directory.'/*.php') ?: [] as $file) {
        $source = (string) file_get_contents($file);
        $name = basename($file);

        foreach (token_get_all($source) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }

            $qualified = ltrim($token[1], '\\');

            if (str_contains($qualified, '\\') && ! str_starts_with($qualified, 'Flexipos\\Contracts\\')) {
                $found[] = $name.': '.$qualified;
            }
        }

        if (preg_match_all('/^use\s+(?:function\s+|const\s+)?([^;{]+);/m', SourceRules::codeOnly($source), $imports) > 0) {
            foreach ($imports[1] as $import) {
                $import = trim($import);

                if (! str_contains($import, '\\') && ! notifScanIsCoreClass($import)) {
                    $found[] = $name.': '.$import;
                }
            }
        }
    }

    return array_values(array_unique($found));
}

function notifScanIsCoreClass(string $name): bool
{
    foreach ([class_exists(...), interface_exists(...), enum_exists(...)] as $exists) {
        if ($exists($name) && (new ReflectionClass($name))->isInternal()) {
            return true;
        }
    }

    return false;
}

/**
 * The five table migrations seed nothing: no insert call, no raw insert.
 *
 * @return list<string>
 */
function notifScanMigrationSeeds(string $root): array
{
    $found = [];

    foreach (notifScanOwnMigrations($root) as $path) {
        $source = (string) file_get_contents($root.'/'.$path);

        if (preg_match('/(?:->|::)(?:insert|insertGetId|insertOrIgnore|insertUsing|upsert|updateOrInsert)\s*\(/', SourceRules::codeOnly($source)) === 1) {
            $found[] = $path.': calls an insert verb';
        }

        foreach (notifScanLiterals($source) as $literal) {
            if (preg_match('/\b(?:insert|replace)\s+(?:ignore\s+)?into\b/i', $literal) === 1) {
                $found[] = $path.': a raw insert statement';
            }
        }
    }

    return $found;
}

const NOTIF_SCAN_DELIVERY_LINKS = 'packages/notifications/src/Deliveries/DatabaseDeliveryLinks.php';

const NOTIF_SCAN_DELIVERY_ROWS = 'packages/notifications/src/Deliveries/DeliveryRows.php';

/**
 * `DeliveryLinks`' shared lock (T-040b step 28, B9, B14): the database answer
 * reads the delivery through `DeliveryRows::forShare()` and through nothing
 * else, and that read takes a **shared** lock and not an update lock, so two
 * communications can link one delivery at once while the purge's delete waits.
 * The answer names no table and no builder of its own.
 *
 * @return list<string>
 */
function notifScanDeliveryLinks(string $root): array
{
    $found = [];

    $links = $root.'/'.NOTIF_SCAN_DELIVERY_LINKS;
    $rows = $root.'/'.NOTIF_SCAN_DELIVERY_ROWS;

    if (! is_file($links) || ! is_file($rows)) {
        return ['DatabaseDeliveryLinks or DeliveryRows is missing'];
    }

    $linksCode = SourceRules::codeOnly((string) file_get_contents($links));

    if (preg_match('/\$this->rows->forShare\s*\(/', $linksCode) !== 1) {
        $found[] = 'DatabaseDeliveryLinks does not read through DeliveryRows::forShare';
    }

    // Any other call on the rows object is a read that takes a different lock, or none.
    if (preg_match_all('/\$this->rows->(\w+)\s*\(/', $linksCode, $calls) > 0) {
        foreach (array_unique($calls[1]) as $call) {
            if ($call !== 'forShare') {
                $found[] = 'DatabaseDeliveryLinks calls DeliveryRows::'.$call;
            }
        }
    }

    if (preg_match('/->table\s*\(|\bDB::|->from\s*\(/', $linksCode) === 1) {
        $found[] = 'DatabaseDeliveryLinks builds a query of its own';
    }

    if (preg_match('/->transactionLevel\s*\(/', $linksCode) !== 1) {
        $found[] = 'DatabaseDeliveryLinks does not check that a transaction is open';
    }

    $share = notifScanMethods(SourceRules::codeOnly((string) file_get_contents($rows)))['forShare'] ?? null;

    if ($share === null) {
        $found[] = 'DeliveryRows::forShare is missing';
    } else {
        if (preg_match('/->sharedLock\s*\(/', $share) !== 1) {
            $found[] = 'DeliveryRows::forShare takes no shared lock';
        }

        if (preg_match('/->lockForUpdate\s*\(/', $share) === 1) {
            $found[] = 'DeliveryRows::forShare takes an update lock';
        }
    }

    return $found;
}

/**
 * `packages/customers/src` names no `Flexipos\Notifications\` symbol (T-040b C-30,
 * B17's boundary half, beside deptrac). Customers reaches notifications only through
 * the published `Flexipos\Contracts\Notifications` contracts. The table half of the
 * rule is already `notifScanTableNames`, which reads everything outside the package.
 *
 * @return list<string> "path: symbol"
 */
function notifScanCustomersSymbols(string $root): array
{
    $found = [];

    foreach (notifScanProduction($root) as $path => $source) {
        if (! str_starts_with($path, 'packages/customers/src/')) {
            continue;
        }

        if (preg_match_all('/\\\\?Flexipos\\\\Notifications\\\\[\w\\\\]*/', SourceRules::codeOnly($source), $symbols) > 0) {
            foreach (array_unique($symbols[0]) as $symbol) {
                $found[] = $path.': '.ltrim($symbol, '\\');
            }
        }
    }

    return $found;
}
