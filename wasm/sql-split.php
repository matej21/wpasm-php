<?php

declare(strict_types=1);

/**
 * Split a SQL dump into statements at top-level semicolons (quotes, backslash escapes and
 * `--`/`#` line comments aware). Enough for the upstream WPASM seed files.
 *
 * @return list<string>
 */
function wasm_split_sql(string $sql): array
{
    $out = [];
    $cur = '';
    $len = strlen($sql);
    $quote = null;
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($quote !== null) {
            $cur .= $c;
            if ($c === '\\' && $i + 1 < $len) {
                $cur .= $sql[++$i];
            } elseif ($c === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $quote = $c;
        } elseif (($c === '-' && substr($sql, $i, 3) === '-- ') || $c === '#') {
            $nl = strpos($sql, "\n", $i);
            $i = $nl === false ? $len : $nl;
            continue;
        } elseif ($c === ';') {
            if (trim($cur) !== '') {
                $out[] = trim($cur);
            }
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    if (trim($cur) !== '') {
        $out[] = trim($cur);
    }
    return $out;
}
