<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor-src/sqlite-database-integration/packages/mysql-on-sqlite/src/load.php';
require_once __DIR__ . '/sql-split.php';

/**
 * Open the WPASM SQLite database through the Playground translator, with MariaDB's server
 * settings from tools/db/setup.sh (non-strict sql_mode).
 */
function wasm_open_sqlite(string $path): WP_MySQL_On_SQLite
{
    $pdo = new WP_MySQL_On_SQLite('mysql-on-sqlite:path=' . str_replace(';', ';;', $path) . ';dbname=wordpress');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->query("SET SESSION sql_mode = ''");
    return $pdo;
}

/**
 * Load the upstream seed files like tools/db/setup.sh does. SUBSTRING_INDEX (used once by the
 * shop demo seed, never by WPASM) is missing from the translator, so it is registered here.
 *
 * @param list<string> $files
 * @return list<string> failed statements with their errors
 */
function wasm_seed_sqlite(WP_MySQL_On_SQLite $pdo, array $files): array
{
    $pdo->get_sqlite_pdo()->sqliteCreateFunction('SUBSTRING_INDEX', static function (?string $s, ?string $delim, ?int $count): ?string {
        if ($s === null || $delim === null || $count === null || $delim === '') {
            return $s === null ? null : '';
        }
        $parts = explode($delim, $s);
        return implode($delim, $count >= 0 ? array_slice($parts, 0, $count) : array_slice($parts, $count));
    }, 3);
    $failed = [];
    foreach ($files as $file) {
        foreach (wasm_split_sql((string) file_get_contents($file)) as $stmt) {
            try {
                $pdo->query($stmt);
            } catch (Throwable $e) {
                $failed[] = substr($stmt, 0, 120) . ' => ' . $e->getMessage();
            }
        }
    }
    return $failed;
}
