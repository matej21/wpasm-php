<?php

declare(strict_types=1);

namespace WpasmPhp\Wpasm;

use WpasmPhp\Linux\DatabaseConnector;
use WpasmPhp\Linux\DatabaseEndpoint;

/** Deployment configuration of the WPASM guest. */
final class Config
{
    /** Guest path where WPASM expects its static files (WP_ABSPATH). */
    public string $abspath = '/var/www/wordpress/';
    public string $dbHost = '127.0.0.1';
    public int $dbPort = 3306;
    public string $dbUser = 'wp';
    public string $dbPass = 'wppass';
    public string $dbName = 'wordpress';
    /** Host Unix socket of the database; the guest still sees an IPv4 endpoint (dbHost:dbPort). */
    public ?string $dbSocket = null;
    /** In-process database server (e.g. the SQLite shim in wasm/); the guest still sees dbHost:dbPort. */
    public ?DatabaseConnector $dbConnector = null;
    public string $tablePrefix = 'wp_';
    /** Guest instruction budget per request (protects the host from a runaway guest). */
    public int $maxInstructions = 2_000_000_000;
    /** Wall-clock seconds per request; 0 = unlimited. */
    public float $timeLimit = 0.0;
    /** Largest accepted request body; larger requests get 413 before the guest starts. */
    public int $maxBodyBytes = 8 << 20;
    public ?int $fixedTime = null;

    public function __construct(
        public string $binary,
        public string $docroot,
    ) {
    }

    /**
     * Builds the config from an array (e.g. config.php) with WPASM_* environment overrides.
     *
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values, string $baseDir): self
    {
        $env = static function (string $name, mixed $default): mixed {
            $v = getenv($name);
            return $v === false ? $default : $v;
        };
        $path = static fn (string $p): string => str_starts_with($p, '/') ? $p : $baseDir . '/' . $p;
        $c = new self(
            $path((string) $env('WPASM_BINARY', $values['binary'] ?? 'guest/wp-fcgi')),
            $path((string) $env('WPASM_DOCROOT', $values['docroot'] ?? 'guest/static')),
        );
        $c->dbHost = (string) $env('WPASM_DB_HOST', $values['db_host'] ?? $c->dbHost);
        $c->dbPort = (int) $env('WPASM_DB_PORT', $values['db_port'] ?? $c->dbPort);
        $c->dbUser = (string) $env('WPASM_DB_USER', $values['db_user'] ?? $c->dbUser);
        $c->dbPass = (string) $env('WPASM_DB_PASS', $values['db_pass'] ?? $c->dbPass);
        $c->dbName = (string) $env('WPASM_DB_NAME', $values['db_name'] ?? $c->dbName);
        $socket = $env('WPASM_DB_SOCKET', $values['db_socket'] ?? null);
        $c->dbSocket = is_string($socket) && $socket !== '' ? $socket : null;
        $c->tablePrefix = (string) $env('WPASM_TABLE_PREFIX', $values['table_prefix'] ?? $c->tablePrefix);
        $c->maxInstructions = (int) $env('WPASM_MAX_INSTRUCTIONS', $values['max_instructions'] ?? $c->maxInstructions);
        $c->timeLimit = (float) $env('WPASM_TIME_LIMIT', $values['time_limit'] ?? $c->timeLimit);
        $c->maxBodyBytes = (int) $env('WPASM_MAX_BODY_BYTES', $values['max_body_bytes'] ?? $c->maxBodyBytes);
        return $c;
    }

    public function database(): DatabaseEndpoint
    {
        if ($this->dbConnector !== null) {
            return new DatabaseEndpoint('127.0.0.1', $this->dbPort, 'in-process', $this->dbConnector);
        }
        if ($this->dbSocket !== null) {
            return new DatabaseEndpoint('127.0.0.1', $this->dbPort, 'unix://' . $this->dbSocket);
        }
        return DatabaseEndpoint::fromHost($this->dbHost, $this->dbPort);
    }

    /** @return array<string, string> guest environment */
    public function guestEnv(DatabaseEndpoint $db): array
    {
        return [
            'WP_HTTP_PORT' => '0',
            'WP_FCGI_CHILDREN' => '1',
            'WP_TURBO' => '0',
            'WP_DB_HOST' => $db->ip,
            'WP_DB_PORT' => (string) $db->port,
            'WP_DB_USER' => $this->dbUser,
            'WP_DB_PASS' => $this->dbPass,
            'WP_DB_NAME' => $this->dbName,
            'WP_TABLE_PREFIX' => $this->tablePrefix,
            'WP_ABSPATH' => $this->abspath,
            'TZ' => 'UTC',
        ];
    }
}
