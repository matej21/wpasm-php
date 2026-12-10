<?php

declare(strict_types=1);

namespace WpasmPhp\Wasm;

use WP_MySQL_Proxy\Logger;

/**
 * The proxy's Logger writes to STDERR, which php-wasm does not define. This one keeps the shim's
 * internal errors and warnings for the caller and also passes them to error_log().
 */
final class ShimLogger extends Logger
{
    /** @var list<string> */
    public array $messages = [];

    public function log(string $level, string $message, array $context = []): void
    {
        if ($level !== self::LEVEL_ERROR && $level !== self::LEVEL_WARNING) {
            return;
        }
        $replace = [];
        foreach ($context as $key => $value) {
            $replace['{' . $key . '}'] = is_scalar($value) ? (string) $value : get_debug_type($value);
        }
        $line = "[$level] " . strtr($message, $replace);
        $this->messages[] = $line;
        error_log('mysql shim: ' . $line);
    }
}
